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
 * Persistence for admin_accounts in wow_cms.
 *
 * accountId is a plain copy of acore_auth.account.id; there is no
 * cross-database foreign key. Implementations must use prepared
 * statements only. Admin checks read this table alone: a missing
 * row is never an admin, whatever any other table says.
 */
interface AdminAccountRepositoryInterface
{
    /**
     * Return true only when a row exists for the account.
     */
    public function isAdmin(int $accountId): bool;

    /**
     * Grant admin to one account. Granting an account that is
     * already an admin is a no-op for the stored row: the original
     * granted_at is kept, and the original granted_by is kept
     * whenever one was recorded.
     */
    public function grant(int $accountId, ?string $grantedBy, DateTimeImmutable $now): void;

    /**
     * Remove admin from one account. Revoking an account that is
     * not an admin changes nothing.
     */
    public function revoke(int $accountId): void;

    /**
     * Return every admin account id, ordered by account id.
     *
     * @return list<int>
     */
    public function listAdminIds(): array;
}
