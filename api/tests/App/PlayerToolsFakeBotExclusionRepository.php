<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\Characters\BotExclusionRepositoryInterface;

/**
 * In-memory bot exclusion lists for player tool handler tests.
 */
final class PlayerToolsFakeBotExclusionRepository implements BotExclusionRepositoryInterface
{
    /**
     * @var list<int>
     */
    public array $excludedAccountIds = [];

    /**
     * @var list<int>
     */
    public array $excludedGuids = [];

    public function addAccount(int $accountId, string $source, ?string $addedBy = null): void
    {
        if (!in_array($accountId, $this->excludedAccountIds, true)) {
            $this->excludedAccountIds[] = $accountId;
        }
    }

    public function removeAccount(int $accountId): void
    {
        $this->excludedAccountIds = array_values(array_filter(
            $this->excludedAccountIds,
            static fn (int $id): bool => $id !== $accountId,
        ));
    }

    public function isAccountExcluded(int $accountId): bool
    {
        return in_array($accountId, $this->excludedAccountIds, true);
    }

    /**
     * @return list<int>
     */
    public function excludedAccountIds(): array
    {
        $ids = $this->excludedAccountIds;
        sort($ids);

        return $ids;
    }

    /**
     * @return list<int>
     */
    public function excludedAccountIdsBySource(string $source): array
    {
        return [];
    }

    public function addCharacter(int $guid, string $source, ?string $addedBy = null): void
    {
        if (!in_array($guid, $this->excludedGuids, true)) {
            $this->excludedGuids[] = $guid;
        }
    }

    public function removeCharacter(int $guid): void
    {
        $this->excludedGuids = array_values(array_filter(
            $this->excludedGuids,
            static fn (int $id): bool => $id !== $guid,
        ));
    }

    public function isCharacterExcluded(int $guid): bool
    {
        return in_array($guid, $this->excludedGuids, true);
    }

    /**
     * @return list<int>
     */
    public function excludedCharacterGuids(): array
    {
        $guids = $this->excludedGuids;
        sort($guids);

        return $guids;
    }

    public function excludedCharacterGuidsBySource(string $source): array
    {
        return [];
    }

}
