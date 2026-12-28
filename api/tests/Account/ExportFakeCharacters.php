<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Account;

use App\Characters\CharacterRecord;
use App\Characters\CharacterRepositoryInterface;

final class ExportFakeCharacters implements CharacterRepositoryInterface
{
    /**
     * @var list<CharacterRecord>
     */
    public array $records = [];

    public function listByAccountId(int $accountId): array
    {
        return array_values(array_filter(
            $this->records,
            static fn (CharacterRecord $record): bool => $record->accountId === $accountId,
        ));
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
        return null;
    }

    public function guildRoster(int $guildId): array
    {
        return [];
    }

    public function findByName(string $name): ?CharacterRecord
    {
        return null;
    }

    public function listAchievementsByGuid(int $guid, int $limit = 100): array
    {
        return [];
    }

    public function searchGuildsByName(string $query, int $limit = 10): array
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
