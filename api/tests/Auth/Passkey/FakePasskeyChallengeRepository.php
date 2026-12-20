<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth\Passkey;

use App\Auth\Passkey\PasskeyChallengeRecord;
use App\Auth\Passkey\PasskeyChallengeRepositoryInterface;
use DateTimeImmutable;
use DateTimeZone;

/**
 * In-memory PasskeyChallengeRepositoryInterface for service
 * tests. Mirrors the PDO semantics: consume() deletes the
 * matched row either way, returns the record only when the
 * challenge is unexpired at $now, and never matches across
 * purposes.
 */
final class FakePasskeyChallengeRepository implements PasskeyChallengeRepositoryInterface
{
    /**
     * @var list<PasskeyChallengeRecord>
     */
    public array $records = [];

    private int $nextId = 1;

    public function save(
        ?int $accountId,
        string $purpose,
        string $challenge,
        DateTimeImmutable $expiresAt,
    ): void {
        $this->records[] = new PasskeyChallengeRecord(
            id: $this->nextId++,
            accountId: $accountId,
            purpose: $purpose,
            challenge: $challenge,
            createdAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
            expiresAt: $expiresAt,
        );
    }

    public function consume(
        string $challenge,
        string $purpose,
        DateTimeImmutable $now,
    ): ?PasskeyChallengeRecord {
        foreach ($this->records as $index => $record) {
            if ($record->challenge !== $challenge || $record->purpose !== $purpose) {
                continue;
            }

            $remaining = [];
            foreach ($this->records as $otherIndex => $other) {
                if ($otherIndex !== $index) {
                    $remaining[] = $other;
                }
            }
            $this->records = $remaining;

            return $now < $record->expiresAt ? $record : null;
        }

        return null;
    }

    public function deleteExpired(DateTimeImmutable $now): int
    {
        $deleted = 0;
        $remaining = [];
        foreach ($this->records as $record) {
            if ($record->expiresAt <= $now) {
                $deleted++;
            } else {
                $remaining[] = $record;
            }
        }

        $this->records = $remaining;

        return $deleted;
    }

    public function deleteForAccount(int $accountId): int
    {
        $deleted = 0;
        $remaining = [];
        foreach ($this->records as $record) {
            if ($record->accountId === $accountId) {
                $deleted++;
            } else {
                $remaining[] = $record;
            }
        }

        $this->records = $remaining;

        return $deleted;
    }
}
