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
 * One consumed challenge row. consume() hands this back exactly
 * once, as it deletes the row; every failure is null (unknown,
 * wrong purpose, expired). Null accountId here means a SUCCESSFUL
 * pre-login consume - validity is the record existing at all,
 * not the account id. Read it that way or sign-in breaks.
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
 * Single-use challenges. Prepared statements only. save() stores
 * before options reach the browser; consume() deletes in the
 * same transaction it proves presence, so one challenge finishes
 * at most one ceremony even under concurrent retries. Replay
 * is the entire threat model here. Act like it.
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
