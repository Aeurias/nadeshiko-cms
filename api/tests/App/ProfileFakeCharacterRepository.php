<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\Characters\CharacterRecord;
use App\Characters\CharacterRepositoryInterface;

/**
 * In-memory character store recording the account id it was
 * asked for, so tests can prove binding to the session account.
 */
final class ProfileFakeCharacterRepository implements CharacterRepositoryInterface
{
    /**
     * @var array<int, list<CharacterRecord>>
     */
    public array $recordsByAccountId = [];

    public ?int $lastListAccountId = null;

    /**
     * @return list<CharacterRecord>
     */
    public function listByAccountId(int $accountId): array
    {
        $this->lastListAccountId = $accountId;

        return $this->recordsByAccountId[$accountId] ?? [];
    }

    /**
     * @return list<CharacterRecord>
     */
    public function listOnline(int $limit, int $offset = 0): array
    {
        return [];
    }

    public function listOnlineAll(): array
    {
        return [];
    }

    public function findByGuid(int $guid): ?CharacterRecord
    {
        foreach ($this->recordsByAccountId as $records) {
            foreach ($records as $record) {
                if ($record->guid === $guid) {
                    return $record;
                }
            }
        }

        return null;
    }

    /**
     * @return list<CharacterRecord>
     */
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
        foreach ($this->recordsByAccountId as $records) {
            foreach ($records as $record) {
                if ($record->name === $name) {
                    return $record;
                }
            }
        }

        return null;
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
