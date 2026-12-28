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
use RuntimeException;

/**
 * In-memory character repository for the landing page tests.
 *
 * listOnline records the limit it was asked for and can fail on
 * demand, so tests can prove the handler's fail-soft behaviour.
 */
final class HomeFakeCharacterRepository implements CharacterRepositoryInterface
{
    /**
     * @var list<CharacterRecord>
     */
    public array $online = [];

    public ?int $lastLimit = null;

    public ?int $lastOffset = null;

    /**
     * @var array<int, string>
     */
    public array $guildNames = [];

    public bool $fail = false;

    /**
     * @return list<CharacterRecord>
     */
    public function listOnline(int $limit, int $offset = 0): array
    {
        $this->lastLimit = $limit;
        $this->lastOffset = $offset;

        if ($this->fail) {
            throw new RuntimeException('Character database unavailable.');
        }

        return array_slice($this->online, $offset, $limit);
    }

    /**
     * @return list<CharacterRecord>
     */
    public function listOnlineAll(): array
    {
        if ($this->fail) {
            throw new RuntimeException('Character database unavailable.');
        }

        return $this->online;
    }

    public function listByAccountId(int $accountId): array
    {
        return [];
    }

    public function findByGuid(int $guid): ?CharacterRecord
    {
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
        return array_intersect_key($this->guildNames, array_flip($guildIds));
    }
}
