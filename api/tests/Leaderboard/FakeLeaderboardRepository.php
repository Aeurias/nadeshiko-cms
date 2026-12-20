<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Leaderboard;

use App\Leaderboard\LeaderboardEntryRecord;
use App\Leaderboard\LeaderboardRepositoryInterface;
use DateTimeImmutable;

/**
 * In-memory snapshot store recording every replace, so builder
 * tests can prove which boards were replaced with what.
 */
final class FakeLeaderboardRepository implements LeaderboardRepositoryInterface
{
    /**
     * @var array<string, list<LeaderboardEntryRecord>>
     */
    public array $boards = [];

    /**
     * @var list<DateTimeImmutable>
     */
    public array $builtAts = [];

    /**
     * @param list<LeaderboardEntryRecord> $entries
     */
    public function replaceBoard(string $boardKey, array $entries, DateTimeImmutable $builtAt): void
    {
        $this->boards[$boardKey] = $entries;
        $this->builtAts[] = $builtAt;
    }

    public function listBoard(string $boardKey, int $limit = 100): array
    {
        $entries = $this->boards[$boardKey] ?? [];
        usort(
            $entries,
            static function (LeaderboardEntryRecord $left, LeaderboardEntryRecord $right): int {
                $byScore = $right->score <=> $left->score;
                if ($byScore !== 0) {
                    return $byScore;
                }

                return ($left->achievedAt ?? '') <=> ($right->achievedAt ?? '');
            },
        );

        return array_slice($entries, 0, $limit);
    }
}
