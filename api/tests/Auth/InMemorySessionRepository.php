<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth;

use App\Session\SessionRecord;
use App\Session\SessionRepositoryInterface;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;

/**
 * Test-only in-memory session store. Production persistence is the PDO
 * repository from a separate task; this fake exists only so the unit
 * suite can exercise SessionService without a database.
 */
final class InMemorySessionRepository implements SessionRepositoryInterface
{
    /**
     * @var array<string, SessionRecord>
     */
    private array $recordsByTokenHash = [];

    /**
     * Optional test clock for expiry filtering, so a pinned test
     * time is not compared against the real clock.
     *
     * @var null|\Closure(): DateTimeImmutable
     */
    private readonly ?\Closure $clock;

    /**
     * @param null|\Closure(): DateTimeImmutable $clock
     */
    public function __construct(?\Closure $clock = null)
    {
        $this->clock = $clock;
    }

    public function create(SessionRecord $record): void
    {
        if (isset($this->recordsByTokenHash[$record->tokenHash])) {
            throw new LogicException('Session token hash already exists.');
        }

        $this->recordsByTokenHash[$record->tokenHash] = $record;
    }

    public function replaceSession(SessionRecord $newRecord, string $oldTokenHash): void
    {
        if ($newRecord->tokenHash !== $oldTokenHash
            && isset($this->recordsByTokenHash[$newRecord->tokenHash])) {
            throw new LogicException('Session token hash already exists.');
        }

        unset($this->recordsByTokenHash[$oldTokenHash]);
        $this->recordsByTokenHash[$newRecord->tokenHash] = $newRecord;
    }

    public function findByTokenHash(string $tokenHash): ?SessionRecord
    {
        return $this->recordsByTokenHash[$tokenHash] ?? null;
    }

    public function update(SessionRecord $record): void
    {
        if (!isset($this->recordsByTokenHash[$record->tokenHash])) {
            throw new LogicException('Cannot update an unknown session.');
        }

        $this->recordsByTokenHash[$record->tokenHash] = $record;
    }

    public function setClaimRestricted(string $tokenHash, bool $restricted): void
    {
        $record = $this->recordsByTokenHash[$tokenHash] ?? null;
        if ($record === null) {
            return;
        }

        $this->recordsByTokenHash[$tokenHash] = $record->withClaimRestricted($restricted);
    }

    public function touchSession(string $tokenHash, DateTimeImmutable $idleExpiresAt, DateTimeImmutable $now): bool
    {
        $record = $this->recordsByTokenHash[$tokenHash] ?? null;
        if ($record === null || $record->isExpiredAt($now)) {
            return false;
        }

        $this->recordsByTokenHash[$tokenHash] = $record->withActivity($now, $idleExpiresAt);

        return true;
    }

    public function deleteByTokenHash(string $tokenHash): void
    {
        unset($this->recordsByTokenHash[$tokenHash]);
    }

    public function deleteAllForAccount(int $accountId, ?string $exceptTokenHash): void
    {
        foreach ($this->recordsByTokenHash as $tokenHash => $record) {
            if ($record->accountId === $accountId && $tokenHash !== $exceptTokenHash) {
                unset($this->recordsByTokenHash[$tokenHash]);
            }
        }
    }

    /**
     * @return list<SessionRecord>
     */
    public function listForAccount(int $accountId, int $limit = 20): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Session listing limit must be positive.');
        }

        $now = $this->clock !== null ? ($this->clock)() : new DateTimeImmutable();
        $matching = [];
        foreach ($this->recordsByTokenHash as $record) {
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

    public function deleteOthersForAccount(int $accountId, string $exceptTokenHash): void
    {
        $this->deleteAllForAccount($accountId, $exceptTokenHash);
    }

    public function deleteExpired(DateTimeImmutable $now): int
    {
        $deleted = 0;
        foreach ($this->recordsByTokenHash as $tokenHash => $record) {
            if ($record->isExpiredAt($now)) {
                unset($this->recordsByTokenHash[$tokenHash]);
                $deleted++;
            }
        }

        return $deleted;
    }

    public function count(): int
    {
        return count($this->recordsByTokenHash);
    }
}
