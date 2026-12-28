<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Tool;

use App\Characters\CharacterRecord;
use App\Characters\CharacterRepositoryInterface;

/**
 * In-memory character repository keyed by exact stored name.
 * findByName matches case-insensitively, like the PDO adapter.
 */
final class FakeCharacterRepository implements CharacterRepositoryInterface
{
    /** @var array<string, CharacterRecord> Keyed by lowercase name. */
    private array $byName = [];

    public function add(CharacterRecord $record): void
    {
        $this->byName[mb_strtolower($record->name, 'UTF-8')] = $record;
    }

    public function listByAccountId(int $accountId): array
    {
        $records = [];
        foreach ($this->byName as $record) {
            if ($record->accountId === $accountId) {
                $records[] = $record;
            }
        }

        return $records;
    }

    /**
     * @return list<CharacterRecord>
     */
    public function listOnline(int $limit, int $offset = 0): array
    {
        return [];
    }

    /**
     * @return list<CharacterRecord>
     */
    public function listOnlineAll(): array
    {
        return [];
    }

    public function findByGuid(int $guid): ?CharacterRecord
    {
        foreach ($this->byName as $record) {
            if ($record->guid === $guid) {
                return $record;
            }
        }

        return null;
    }

    public function guildRoster(int $guildId): array
    {
        return [];
    }

    /**
     * @return list<array{guildId: int, name: string, memberCount: int, leaderGuid: int, leaderAccountId: int}>
     */
    public function searchGuildsByName(string $query, int $limit = 10): array
    {
        return [];
    }

    public function findByName(string $name): ?CharacterRecord
    {
        return $this->byName[mb_strtolower($name, 'UTF-8')] ?? null;
    }

    /**
     * @return list<array{achievement: int, created_at: string}>
     */
    public function listAchievementsByGuid(int $guid, int $limit = 100): array
    {
        return [];
    }

    /**
     * @param list<int> $guildIds
     *
     * @return array<int, string>
     */
    public function guildNamesByIds(array $guildIds): array
    {
        return [];
    }
}
