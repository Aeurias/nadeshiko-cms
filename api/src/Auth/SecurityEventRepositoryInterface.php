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
 * Per-account security event persistence (login history).
 *
 * One row per sign-in success or failure, plus the other
 * account security events in SecurityEventType. The account
 * owner sees their own events through listForAccount(); the
 * rows are also the evidence base for future
 * unrecognised-sign-in alerts.
 *
 * Implementations must use prepared statements and store only
 * the fields named here: never passwords, tokens, salts,
 * verifiers or raw email addresses.
 *
 * There is deliberately no GeoIP in this layer (owner decision): a coarse location label may be derived
 * later from an operator-enabled local GeoIP database, off by
 * default, with no IP addresses sent to third parties. No geo
 * data is stored here.
 */
interface SecurityEventRepositoryInterface
{
    /**
     * Record one security event and return its new row id.
     *
     * The timestamp is taken inside the implementation from its
     * own UTC clock; callers pass event context only. For a
     * failure against an unknown username, pass a null account
     * id and the canonical lookup snapshot as the username. The
     * sign-in method is free-form ('password', 'passkey',
     * 'oauth:google', ...). Nullable strings are trimmed,
     * empty becomes null, and values are capped at their column
     * lengths in code points.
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
     * List one account's events, newest first, for the owner
     * login-history view. Events recorded against an unknown
     * username (null account id) never appear here.
     *
     * The limit must be between 1 and 200 inclusive and the
     * offset must be zero or greater; anything else raises
     * InvalidArgumentException, matching the session listing
     * guard in PdoSessionRepository.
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
