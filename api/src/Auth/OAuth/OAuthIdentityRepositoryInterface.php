<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth\OAuth;

use DateTimeImmutable;

/**
 * Linked identities in wow_cms. Rows are created ONLY by
 * linkAccount() during a valid owner session - linking by
 * matching email is banned, emails prove nothing. Sign-in only
 * looks up; it creates nothing. No provider token stored, ever.
 *
 * Upsert key is (provider, providerUserId) but ownership NEVER
 * moves: re-link from another account is refused outright.
 * Owner re-link replaces email only when a new one is supplied;
 * null never erases the captured address.
 */
interface OAuthIdentityRepositoryInterface
{
    public function findByProvider(string $provider, string $providerUserId): ?OAuthIdentityRecord;

    /**
     * Find the identity linked for one provider and account, or
     * null when nothing is linked. Used by the unlink flow,
     * which knows the provider and account but not the
     * provider-side user id.
     */
    public function findForAccount(string $provider, int $accountId): ?OAuthIdentityRecord;

    /**
     * List every identity linked to one account, ordered by
     * provider, for account data export.
     *
     * @return list<OAuthIdentityRecord>
     */
    public function listForAccount(int $accountId): array;

    public function linkAccount(
        string $provider,
        string $providerUserId,
        int $accountId,
        ?string $email,
    ): OAuthIdentityRecord;

    public function touchLogin(string $provider, string $providerUserId, DateTimeImmutable $at): void;

    public function deleteForAccount(string $provider, int $accountId): void;
}
