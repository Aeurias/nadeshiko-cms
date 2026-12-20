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
 * Server-side session persistence.
 *
 * The PDO implementation lands in a separate task. Implementations must
 * use prepared statements and store only the SHA-256 token hash from
 * SessionRecord; raw session tokens never reach a repository.
 */
interface SessionRepositoryInterface
{
    public function create(SessionRecord $record): void;

    /**
     * Atomically insert the new session record and delete the old
     * one identified by token hash, so regeneration never leaves
     * both (or neither) sessions live. Implementations must make
     * the pair all-or-nothing: PDO in a single transaction,
     * in-memory stores as one equivalent step.
     */
    public function replaceSession(SessionRecord $newRecord, string $oldTokenHash): void;

    public function findByTokenHash(string $tokenHash): ?SessionRecord;

    /**
     * List one account's sessions, newest first, for the sessions
     * page. Only non-expired sessions are returned: a session whose
     * idle or absolute expiry has passed at the time of the call is
     * excluded (see SessionRecord::isExpiredAt()). Excluded rows are
     * not deleted here; expiry cleanup stays with the caller.
     *
     * IP address and user-agent are not returned: SessionRecord does
     * not carry them yet. database/003_session_listing.sql adds
     * their columns for the follow-up that captures them at login
     * and projects them to the listing.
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
     * Slide one live session's idle expiry in a single update:
     * sets idle_expires_at to $idleExpiresAt and last_seen_at to
     * $now, only where the stored idle and absolute expiries are
     * both still after $now. Returns true iff one row changed, so
     * an expired or already-revoked session returns false and is
     * left unchanged.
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
