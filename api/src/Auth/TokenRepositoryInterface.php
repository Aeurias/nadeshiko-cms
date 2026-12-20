<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * One stored single-use token row, as read from token_records.
 *
 * Only the SHA-256 hash is stored; the raw token exists only in
 * the link shown to the user once. TokenRecord lives in this file
 * because the allowlist for this change names only the interface
 * file; move it to its own file in a later tidy-up.
 */
final readonly class TokenRecord
{
    public function __construct(
        public int $id,
        public string $username,
        public TokenPurpose $purpose,
        public string $tokenHash,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $expiresAt,
        public ?DateTimeImmutable $consumedAt = null,
        public ?string $email = null,
    ) {
        if ($this->id < 1) {
            throw new InvalidArgumentException('Token record id must be positive.');
        }

        if ($this->username === '') {
            throw new InvalidArgumentException('Token record username must not be empty.');
        }

        if (strlen($this->tokenHash) !== 64 || !ctype_xdigit($this->tokenHash)) {
            throw new InvalidArgumentException('Token hash must be 64 hex characters.');
        }
    }
}

/**
 * Persistence for password-reset and email-verification tokens.
 *
 * Implementations must use prepared statements and store only the
 * SHA-256 token hash. Account linkage is by username because the
 * account may not exist yet for a pending verification flow.
 */
interface TokenRepositoryInterface
{
    public function save(
        string $username,
        TokenPurpose $purpose,
        string $tokenHash,
        DateTimeImmutable $expiresAt,
        ?string $email = null,
    ): int;

    /**
     * Find a token that is unexpired and unconsumed, or null when
     * no row matches all three values.
     */
    public function findActive(
        string $username,
        TokenPurpose $purpose,
        string $tokenHash,
    ): ?TokenRecord;

    /**
     * Find an unconsumed, unexpired token by purpose and hash alone,
     * or null when no row matches. Lets a reset link resolve its
     * account from the token record without a posted username.
     */
    public function findActiveByHash(TokenPurpose $purpose, string $tokenHash): ?TokenRecord;

    /**
     * Mark a token consumed. Returns true only when this call was
     * the one that consumed the row (one affected row); a repeat
     * call on an already-consumed token returns false. An expired
     * token is not consumed and also returns false: the update
     * carries an expires_at predicate, matching findActive().
     */
    public function consume(int $id): bool;

    /**
     * Delete every unconsumed token for one username and purpose,
     * so issuing a fresh token supersedes any earlier one.
     */
    public function deleteActiveForUsername(string $username, TokenPurpose $purpose): void;

    /**
     * Atomically supersede: delete every unconsumed token for one
     * username and purpose and insert the fresh token in one
     * transaction, returning the new token id. Concurrent issuances
     * can never leave two simultaneously active tokens.
     */
    public function replaceActive(
        string $username,
        TokenPurpose $purpose,
        string $tokenHash,
        DateTimeImmutable $expiresAt,
        ?string $email = null,
    ): int;

    /**
     * Delete every expired token and return the number deleted.
     */
    public function deleteExpired(): int;

    /**
     * Delete every token row for one canonical username
     * (recorded-account erasure). Returns rows deleted.
     */
    public function deleteAllForUsername(string $canonicalUsername): int;

    /**
     * Count token rows for one canonical username without
     * deleting (erasure dry-runs).
     */
    public function countForUsername(string $canonicalUsername): int;
}
