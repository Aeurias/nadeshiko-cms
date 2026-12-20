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
 * Persistence for website_bans in wow_cms.
 *
 * accountId is a plain copy of acore_auth.account.id; there is no
 * cross-database foreign key. Implementations must use prepared
 * statements only. One row per account: ban() upserts, so
 * re-banning replaces the stored reason, operator, ban time and
 * expiry. Datetimes are UTC.
 */
interface WebsiteBanRepositoryInterface
{
    /**
     * Place or replace one account's website ban. $reason is the
     * operator-supplied reason, already trimmed and capped at 255
     * characters by the caller, or null for no reason. $expiresAt
     * is null for a permanent ban.
     */
    public function ban(
        int $accountId,
        ?string $reason,
        int $bannedBy,
        DateTimeImmutable $now,
        ?DateTimeImmutable $expiresAt,
    ): void;

    /**
     * Remove one account's website ban. Unbanning an account that
     * is not banned changes nothing.
     */
    public function unban(int $accountId): void;

    /**
     * Return the stored ban row for one account, active or
     * expired, or null when no row exists.
     */
    public function find(int $accountId): ?WebsiteBanRecord;

    /**
     * Return true only when a ban row exists and is active at
     * $now: expires_at is null, or expires_at is after $now.
     */
    public function isBanned(int $accountId, DateTimeImmutable $now): bool;

    /**
     * Return the bans active at $now, newest first, capped at
     * $limit rows.
     *
     * @return list<WebsiteBanRecord>
     */
    public function listActive(DateTimeImmutable $now, int $limit = 50): array;
}
