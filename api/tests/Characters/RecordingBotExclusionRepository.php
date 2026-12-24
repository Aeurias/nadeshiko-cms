<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Characters;

use App\Characters\BotExclusionRepositoryInterface;

/**
 * Records exclusion adds so tests can assert ids, sources and
 * added_by values without a database.
 */
final class RecordingBotExclusionRepository implements BotExclusionRepositoryInterface
{
    /**
     * @var list<array{id: int, source: string, addedBy: ?string}>
     */
    public array $addedAccounts = [];

    /**
     * @var list<array{id: int, source: string, addedBy: ?string}>
     */
    public array $addedCharacters = [];

    public function addAccount(int $accountId, string $source, ?string $addedBy = null): void
    {
        $this->addedAccounts[] = ['id' => $accountId, 'source' => $source, 'addedBy' => $addedBy];
    }

    public function removeAccount(int $accountId): void
    {
        $this->addedAccounts = array_values(array_filter(
            $this->addedAccounts,
            static fn (array $entry): bool => $entry['id'] !== $accountId,
        ));
    }

    public function isAccountExcluded(int $accountId): bool
    {
        return in_array($accountId, $this->excludedAccountIds(), true);
    }

    public function excludedAccountIds(): array
    {
        $ids = [];
        foreach ($this->addedAccounts as $entry) {
            $ids[$entry['id']] = true;
        }

        $result = array_keys($ids);
        sort($result, SORT_NUMERIC);

        return $result;
    }

    /**
     * @return list<int>
     */
    public function excludedAccountIdsBySource(string $source): array
    {
        $ids = [];
        foreach ($this->addedAccounts as $entry) {
            if ($entry['source'] === $source) {
                $ids[$entry['id']] = true;
            }
        }
        $result = array_keys($ids);
        sort($result, SORT_NUMERIC);

        return $result;
    }

    public function addCharacter(int $guid, string $source, ?string $addedBy = null): void
    {
        $this->addedCharacters[] = ['id' => $guid, 'source' => $source, 'addedBy' => $addedBy];
    }

    public function removeCharacter(int $guid): void
    {
        $this->addedCharacters = array_values(array_filter(
            $this->addedCharacters,
            static fn (array $entry): bool => $entry['id'] !== $guid,
        ));
    }

    public function isCharacterExcluded(int $guid): bool
    {
        return in_array($guid, $this->excludedCharacterGuids(), true);
    }

    public function excludedCharacterGuids(): array
    {
        $ids = [];
        foreach ($this->addedCharacters as $entry) {
            $ids[$entry['id']] = true;
        }

        $result = array_keys($ids);
        sort($result, SORT_NUMERIC);

        return $result;
    }

    /**
     * @return list<int>
     */
    public function excludedCharacterGuidsBySource(string $source): array
    {
        $ids = [];
        foreach ($this->addedCharacters as $entry) {
            if ($entry['source'] === $source) {
                $ids[$entry['id']] = true;
            }
        }
        $result = array_keys($ids);
        sort($result, SORT_NUMERIC);

        return $result;
    }
}
