<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth;

use DateTimeImmutable;

/**
 * Persistence for cms_accounts in wow_cms.
 *
 * accountId is a plain copy of acore_auth.account.id; there is no
 * cross-database foreign key. Implementations must use prepared
 * statements only. Email arguments must already be normalised by
 * the caller (trimmed and lowercased); this layer stores what it
 * is given and never verifies an address on its own.
 */
interface CmsAccountRepositoryInterface
{
    public function findByAccountId(int $accountId): ?CmsAccountRecord;

    /**
     * Return the row for one game account, inserting a bare row
     * with the given source when none exists yet. An existing row
     * is returned unchanged: source and email are never
     * overwritten by this call.
     */
    public function ensureForAccount(int $accountId, CmsAccountSource $source): CmsAccountRecord;

    /**
     * Find one holder of a verified email by exact match on the
     * generated verified_email column, or null when no verified
     * row holds it. Several accounts may verify the same address;
     * the lowest id is returned. Unverified addresses are never
     * found here.
     */
    public function findByVerifiedEmail(string $email): ?CmsAccountRecord;

    /**
     * Set pending_email only. Verified fields, email and claimed_at
     * are untouched, so a pending change reserves nothing.
     */
    public function savePendingEmail(int $accountId, string $email): void;

    /**
     * Promote one address to the verified email in a single
     * transaction: email is set, pending_email is cleared,
     * email_verified_at is set to $now and claimed_at is set to
     * $now only when still null. Returns false with no writes when
     * the account row does not exist. Several accounts may hold the
     * same verified address.
     */
    public function promoteVerifiedEmail(
        int $accountId,
        string $email,
        DateTimeImmutable $now,
    ): bool;

    /**
     * Update last_login_at only. A no-op when no row exists for
     * the account.
     */
    public function touchLogin(int $accountId, DateTimeImmutable $now): void;

    /**
     * Clear pending_email only; verified fields are untouched.
     */
    public function clearPendingEmail(int $accountId): void;

    /**
     * Delete the CMS identity row for erasure. Game account rows
     * in acore_auth are never touched by the CMS.
     */
    public function deleteForAccount(int $accountId): void;
}
