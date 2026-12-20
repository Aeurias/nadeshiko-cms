<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Session\SessionRecord;
use App\Session\SessionRepositoryInterface;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * In-memory session repository for zero-argument wiring.
 *
 * Records live only for the life of the process, so no database
 * is needed until real PDO-backed wiring lands. This is the
 * production default store, not the test fake of the same name
 * under App\Tests\Auth.
 */
final class InMemorySessionRepository implements SessionRepositoryInterface
{
    /**
     * @var array<string, SessionRecord>
     */
    private array $records = [];

    public function create(SessionRecord $record): void
    {
        $this->records[$record->tokenHash] = $record;
    }

    public function replaceSession(SessionRecord $newRecord, string $oldTokenHash): void
    {
        unset($this->records[$oldTokenHash]);
        $this->records[$newRecord->tokenHash] = $newRecord;
    }

    public function findByTokenHash(string $tokenHash): ?SessionRecord
    {
        return $this->records[$tokenHash] ?? null;
    }

    public function listForAccount(int $accountId, int $limit = 20): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Session listing limit must be positive.');
        }

        $now = new DateTimeImmutable();
        $matching = [];
        foreach ($this->records as $record) {
            if ($record->accountId === $accountId && !$record->isExpiredAt($now)) {
                $matching[] = $record;
            }
        }

        usort(
            $matching,
            static fn (SessionRecord $left, SessionRecord $right): int => $right->createdAt <=> $left->createdAt,
        );

        return array_slice($matching, 0, $limit);
    }

    public function update(SessionRecord $record): void
    {
        $this->records[$record->tokenHash] = $record;
    }

    public function setClaimRestricted(string $tokenHash, bool $restricted): void
    {
        $record = $this->records[$tokenHash] ?? null;
        if ($record === null) {
            return;
        }

        $this->records[$tokenHash] = $record->withClaimRestricted($restricted);
    }

    public function touchSession(string $tokenHash, DateTimeImmutable $idleExpiresAt, DateTimeImmutable $now): bool
    {
        $record = $this->records[$tokenHash] ?? null;
        if ($record === null || $record->isExpiredAt($now)) {
            return false;
        }

        $this->records[$tokenHash] = $record->withActivity($now, $idleExpiresAt);

        return true;
    }

    public function deleteByTokenHash(string $tokenHash): void
    {
        unset($this->records[$tokenHash]);
    }

    public function deleteAllForAccount(int $accountId, ?string $exceptTokenHash): void
    {
        foreach ($this->records as $tokenHash => $record) {
            if ($record->accountId === $accountId && $tokenHash !== $exceptTokenHash) {
                unset($this->records[$tokenHash]);
            }
        }
    }

    public function deleteOthersForAccount(int $accountId, string $exceptTokenHash): void
    {
        $this->deleteAllForAccount($accountId, $exceptTokenHash);
    }

    public function deleteExpired(DateTimeImmutable $now): int
    {
        $deleted = 0;
        foreach ($this->records as $tokenHash => $record) {
            if ($record->isExpiredAt($now)) {
                unset($this->records[$tokenHash]);
                $deleted++;
            }
        }

        return $deleted;
    }
}
