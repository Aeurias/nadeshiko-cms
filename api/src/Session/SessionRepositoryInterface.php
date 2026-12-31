<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Session;

use DateTimeImmutable;

/**
 * Server-side sessions. Prepared statements only. Store the
 * SHA-256 token hash from SessionRecord and NOTHING resembling
 * the raw token - a leaked DB must not hand out live sessions.
 */
interface SessionRepositoryInterface
{
    public function create(SessionRecord $record): void;

    /**
     * Insert new, delete old, all or nothing. Regeneration must
     * never leave both live, or neither.
     */
    public function replaceSession(SessionRecord $newRecord, string $oldTokenHash): void;

    public function findByTokenHash(string $tokenHash): ?SessionRecord;

    /**
     * Live sessions only, newest first. Expired rows stay put:
     * cleanup is the caller's job, not this listing's.
     *
     * @return list<SessionRecord>
     */
    public function listForAccount(int $accountId, int $limit = 20): array;

    public function update(SessionRecord $record): void;

    /**
     * Set the claim-restriction flag for one session, without
     * touching any expiry or activity timestamp. An unknown token
     * hash is a no-op.
     */
    public function setClaimRestricted(string $tokenHash, bool $restricted): void;

    /**
     * Slide idle expiry if both expiries are still in the future.
     * True only when one row changed. Expired sessions stay put.
     */
    public function touchSession(string $tokenHash, DateTimeImmutable $idleExpiresAt, DateTimeImmutable $now): bool;

    public function deleteByTokenHash(string $tokenHash): void;

    /**
     * Revoke every session for one account, optionally keeping one
     * session (password change keeps the current session alive).
     */
    public function deleteAllForAccount(int $accountId, ?string $exceptTokenHash): void;

    /**
     * Revoke every session for one account except the given one:
     * the 'sign out everywhere else' action. The non-nullable
     * counterpart of deleteAllForAccount() for callers that always
     * keep the current session.
     */
    public function deleteOthersForAccount(int $accountId, string $exceptTokenHash): void;

    /**
     * Delete every session expired at $now, matching
     * SessionRecord::isExpiredAt(): idle expiry reached OR
     * absolute expiry reached. A session expiring exactly at
     * $now counts as expired. The PDO implementation runs one
     * DELETE per expiry column so each can use its own index,
     * and returns the summed count.
     *
     * @return int number of sessions deleted
     */
    public function deleteExpired(DateTimeImmutable $now): int;
}
