<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth\Passkey;

use DateTimeImmutable;

/**
 * One issued passkey_challenges row, as consumed at ceremony
 * finish time.
 *
 * consume() returns this record once, at the moment the row
 * is deleted, and null for every failure (unknown challenge,
 * wrong purpose, expired). A record with a null accountId is
 * a successful consume of a pre-login authentication
 * challenge, which is exactly why validity is signalled by
 * the record itself rather than by the account id. Datetimes
 * are UTC.
 */
final readonly class PasskeyChallengeRecord
{
    public function __construct(
        public int $id,
        public ?int $accountId,
        public string $purpose,
        public string $challenge,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $expiresAt,
    ) {
    }
}

/**
 * Persistence for single-use WebAuthn ceremony challenges.
 *
 * Implementations must use prepared statements. save()
 * stores one freshly minted challenge before its options
 * reach the browser; consume() proves presence and deletes
 * the row in one transaction, so each challenge finishes at
 * most one ceremony even under concurrent retries.
 */
interface PasskeyChallengeRepositoryInterface
{
    /**
     * Store one issued challenge. accountId is the account
     * for a registration ceremony and null for a pre-login
     * authentication ceremony. purpose is 'registration' or
     * 'authentication' (PasskeyService::PURPOSE_*).
     */
    public function save(
        ?int $accountId,
        string $purpose,
        string $challenge,
        DateTimeImmutable $expiresAt,
    ): void;

    /**
     * Consume one challenge: when an unexpired row matches
     * the challenge bytes and purpose, delete it and return
     * the consumed record; otherwise return null. An expired
     * matching row is deleted as well (opportunistic cleanup)
     * and still returns null. A challenge is valid strictly
     * before its expiry instant. Calling consume() twice with
     * the same value returns the record once, then null.
     */
    public function consume(
        string $challenge,
        string $purpose,
        DateTimeImmutable $now,
    ): ?PasskeyChallengeRecord;

    /**
     * Delete every challenge row expired at $now and return
     * the number deleted. consume() already removes the row
     * it touches, so this sweep only reclaims challenges that
     * were issued and never presented.
     */
    public function deleteExpired(DateTimeImmutable $now): int;

    /**
     * Delete every challenge row for one account and return the
     * number deleted. Used by account erasure: registration
     * challenges carry the account id and must not outlive it.
     */
    public function deleteForAccount(int $accountId): int;
}
