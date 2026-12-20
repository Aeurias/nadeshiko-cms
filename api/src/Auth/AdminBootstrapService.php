<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Operator bootstrap for the admin_accounts table.
 *
 * Promotion is a bootstrap-only path, never a request path: an
 * operator runs it from the CLI after an account already exists
 * and has a verified CMS email. The email check reads
 * cms_accounts.email_verified_at through
 * CmsAccountRepositoryInterface, so an unverified address, or no
 * CMS row at all, can never be promoted.
 *
 * Every failure throws AdminBootstrapException with a fixed
 * message. No username, email address or account id is ever
 * added to a message.
 */
final class AdminBootstrapService
{
    private const GRANTED_BY_MAX_LENGTH = 64;

    public function __construct(
        private readonly AccountRepositoryInterface $accounts,
        private readonly CmsAccountRepositoryInterface $cmsAccounts,
        private readonly AdminAccountRepositoryInterface $admins,
        private readonly ?SecurityEventRepositoryInterface $securityEvents = null,
    ) {
    }

    /**
     * Grant admin to the account with this username and return
     * its account id. Promoting an account that is already an
     * admin returns the same id and leaves the stored grant
     * untouched.
     *
     * @throws AdminBootstrapException When the account is not
     *     found, or its CMS email is not verified.
     */
    public function promoteByUsername(string $username, ?string $grantedBy): int
    {
        $account = $this->accounts->findByUsername(
            Srp6Verifier::asciiUpperOnlyLatin($username),
        );
        if ($account === null) {
            throw new AdminBootstrapException('Account not found.');
        }

        $cmsAccount = $this->cmsAccounts->findByAccountId($account->id);
        if ($cmsAccount === null || $cmsAccount->emailVerifiedAt === null) {
            throw new AdminBootstrapException('Account email is not verified.');
        }

        if ($this->admins->isAdmin($account->id)) {
            return $account->id;
        }

        $this->admins->grant(
            $account->id,
            self::normaliseGrantedBy($grantedBy),
            new DateTimeImmutable('now', new DateTimeZone('UTC')),
        );
        $this->recordEvent($account->id, $account->username, SecurityEventType::AdminGranted);

        return $account->id;
    }

    /**
     * Remove admin from the account with this username. The last
     * remaining admin cannot be removed: demoting that account
     * throws instead, so the site always keeps at least one
     * admin. Demoting an account that is not an admin changes
     * nothing.
     *
     * @throws AdminBootstrapException When the account is not
     *     found, or it is the last admin.
     */
    public function demoteByUsername(string $username): void
    {
        $account = $this->accounts->findByUsername(
            Srp6Verifier::asciiUpperOnlyLatin($username),
        );
        if ($account === null) {
            throw new AdminBootstrapException('Account not found.');
        }

        if (
            $this->admins->isAdmin($account->id)
            && count($this->admins->listAdminIds()) === 1
        ) {
            throw new AdminBootstrapException('Cannot remove the last admin.');
        }

        $wasAdmin = $this->admins->isAdmin($account->id);
        $this->admins->revoke($account->id);

        if ($this->admins->isAdmin($account->id)) {
            throw new AdminBootstrapException('Cannot remove the last admin.');
        }

        if ($wasAdmin) {
            $this->recordEvent($account->id, $account->username, SecurityEventType::AdminRevoked);
        }
    }

    /**
     * Best-effort audit recording: bootstrap outcomes must not
     * fail because the audit store is unavailable.
     */
    private function recordEvent(int $accountId, string $username, SecurityEventType $type): void
    {
        if ($this->securityEvents === null) {
            return;
        }

        try {
            $this->securityEvents->record(
                $accountId,
                Srp6Verifier::asciiUpperOnlyLatin($username),
                $type,
                'cli',
                null,
                null,
            );
        } catch (Throwable) {
        }
    }

    /**
     * List every admin with its game username where the account
     * can still be resolved. An admin id with no game account
     * row resolves to a null username.
     *
     * @return list<array{accountId: int, username: ?string}>
     */
    public function listAdmins(): array
    {
        $admins = [];
        foreach ($this->admins->listAdminIds() as $accountId) {
            $account = $this->accounts->findById($accountId);
            $admins[] = [
                'accountId' => $accountId,
                'username' => $account?->username,
            ];
        }

        return $admins;
    }

    private static function normaliseGrantedBy(?string $grantedBy): ?string
    {
        if ($grantedBy === null) {
            return null;
        }

        $trimmed = trim($grantedBy);
        if ($trimmed === '') {
            return null;
        }

        return mb_substr($trimmed, 0, self::GRANTED_BY_MAX_LENGTH, 'UTF-8');
    }
}
