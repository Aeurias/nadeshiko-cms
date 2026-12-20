<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App\Support;

use App\Auth\TokenPurpose;
use App\Auth\TokenRecord;
use App\Auth\TokenRepositoryInterface;
use Closure;
use DateTimeImmutable;

final class FakeTokenRepository implements TokenRepositoryInterface
{
    /**
     * @var list<TokenRecord>
     */
    public array $records = [];

    public bool $consumeReturnsFalse = false;

    /**
     * @var list<array{username: string, purpose: TokenPurpose}>
     */
    public array $deleteActiveForUsernameCalls = [];

    private int $nextId = 1;

    /**
     * @var Closure(): DateTimeImmutable
     */
    private readonly Closure $clock;

    /**
     * @param Closure(): DateTimeImmutable $clock
     */
    public function __construct(Closure $clock)
    {
        $this->clock = $clock;
    }

    public function save(
        string $username,
        TokenPurpose $purpose,
        string $tokenHash,
        DateTimeImmutable $expiresAt,
        ?string $email = null,
    ): int {
        $id = $this->nextId++;
        $this->records[] = new TokenRecord(
            $id,
            $username,
            $purpose,
            $tokenHash,
            ($this->clock)(),
            $expiresAt,
        );

        return $id;
    }

    public function findActive(
        string $username,
        TokenPurpose $purpose,
        string $tokenHash,
    ): ?TokenRecord {
        $now = ($this->clock)();

        foreach ($this->records as $record) {
            if ($record->username === $username
                && $record->purpose === $purpose
                && hash_equals($record->tokenHash, $tokenHash)
                && $record->consumedAt === null
                && $record->expiresAt > $now) {
                return $record;
            }
        }

        return null;
    }

    public function findActiveByHash(TokenPurpose $purpose, string $tokenHash): ?TokenRecord
    {
        $now = ($this->clock)();

        foreach ($this->records as $record) {
            if ($record->purpose === $purpose
                && hash_equals($record->tokenHash, $tokenHash)
                && $record->consumedAt === null
                && $record->expiresAt > $now) {
                return $record;
            }
        }

        return null;
    }

    public function consume(int $id): bool
    {
        if ($this->consumeReturnsFalse) {
            return false;
        }

        foreach ($this->records as $index => $record) {
            if ($record->id === $id) {
                if ($record->consumedAt !== null) {
                    return false;
                }

                $this->records[$index] = new TokenRecord(
                    $record->id,
                    $record->username,
                    $record->purpose,
                    $record->tokenHash,
                    $record->createdAt,
                    $record->expiresAt,
                    ($this->clock)(),
                );

                return true;
            }
        }

        return false;
    }

    public function replaceActive(
        string $username,
        TokenPurpose $purpose,
        string $tokenHash,
        DateTimeImmutable $expiresAt,
        ?string $email = null,
    ): int {
        $this->deleteActiveForUsername($username, $purpose);

        return $this->save($username, $purpose, $tokenHash, $expiresAt);
    }

    public function deleteActiveForUsername(string $username, TokenPurpose $purpose): void
    {
        $this->deleteActiveForUsernameCalls[] = ['username' => $username, 'purpose' => $purpose];
        $kept = [];

        foreach ($this->records as $record) {
            if ($record->username === $username
                && $record->purpose === $purpose
                && $record->consumedAt === null) {
                continue;
            }

            $kept[] = $record;
        }

        $this->records = $kept;
    }

    public function deleteAllForUsername(string $canonicalUsername): int
    {
        $before = count($this->records);
        $this->records = array_values(array_filter(
            $this->records,
            static fn (TokenRecord $record): bool => $record->username !== $canonicalUsername,
        ));

        return $before - count($this->records);
    }

    public function countForUsername(string $canonicalUsername): int
    {
        $count = 0;
        foreach ($this->records as $record) {
            if ($record->username === $canonicalUsername) {
                $count++;
            }
        }

        return $count;
    }

    public function deleteExpired(): int
    {
        $now = ($this->clock)();
        $kept = [];
        $deleted = 0;

        foreach ($this->records as $record) {
            if ($record->expiresAt <= $now) {
                $deleted++;
            } else {
                $kept[] = $record;
            }
        }

        $this->records = $kept;

        return $deleted;
    }
}
