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
 * Login-history rows: one per sign-in success/failure plus the
 * other SecurityEventType events. Owner reads their own via
 * listForAccount(). Prepared statements only, named fields only:
 * NEVER passwords, tokens, salts, verifiers or raw emails. This
 * table gets subpoena-flavoured attention; keep it boring.
 *
 * No GeoIP here, owner decision. A local DB may derive a coarse
 * label later, off by default, no IPs to third parties. None stored.
 */
interface SecurityEventRepositoryInterface
{
    /**
     * Record one event, return its id. Timestamp is taken inside.
     * Unknown username: null account id plus the lookup name.
     * Strings are trimmed and capped by the implementation.
     */
    public function record(
        ?int $accountId,
        ?string $canonicalUsername,
        SecurityEventType $type,
        ?string $authMethod,
        ?string $ipAddress,
        ?string $userAgent,
    ): int;

    /**
     * One account's events, newest first. Null-account events
     * never appear here. Limit 1 to 200, offset zero or more.
     *
     * @return list<SecurityEventRecord>
     */
    public function listForAccount(int $accountId, int $limit = 50, int $offset = 0): array;

    /**
     * Keyset-page one account's events, newest first, without
     * an offset cap: pass the last row of the previous page as
     * the cursor and receive the next page strictly older than
     * it. Total export paging uses this so accounts with more
     * events than the offset cap still export completely.
     *
     * @return list<SecurityEventRecord>
     */
    public function listForAccountAfter(
        int $accountId,
        int $limit,
        ?SecurityEventRecord $cursor = null,
    ): array;

    /**
     * Retention purge: delete every event created strictly
     * before the given instant and return the number of rows
     * removed. Served by the created_at index.
     */
    public function purgeExpired(DateTimeImmutable $before): int;

    /**
     * Null out direct identifiers (username snapshot, IP,
     * user agent) on retained security events for one account
     * (recorded-account erasure). Returns rows anonymized.
     */
    public function anonymizeForAccount(int $accountId): int;
}
