<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Leaderboard;

/**
 * Builds the raid progression board from per-character raid progress.
 *
 * Deepest tier first, then earliest date, then lowest guid so the
 * order is stable.
 */
final class RaidProgressionBoardBuilder
{
    public function __construct(
        private readonly LeaderboardSnapshotWriter $snapshots,
        private readonly LeaderboardExclusions $exclusions,
    ) {
    }

    /**
     * @param array<int, RaidProgressRecord> $raidProgress
     */
    public function build(array $raidProgress): int
    {
        $candidates = array_values(array_filter(
            $raidProgress,
            fn (RaidProgressRecord $progress): bool => !$this->exclusions->excludes(
                $progress->accountId,
                $progress->guid,
            ),
        ));
        usort(
            $candidates,
            static function (RaidProgressRecord $left, RaidProgressRecord $right): int {
                $order = RaidProgressRecord::compareDepth($left, $right);

                return $order !== 0 ? $order : $left->guid <=> $right->guid;
            },
        );

        $entries = [];
        foreach (array_slice($candidates, 0, LeaderboardBuildRules::BOARD_LIMIT) as $progress) {
            $entries[] = $progress->toEntry(
                LeaderboardEntryRecord::BOARD_RAID_PROGRESSION,
                LeaderboardBuildRules::RAID_TIER_SCORE_MULTIPLIER,
            );
        }

        return $this->snapshots->replace(LeaderboardEntryRecord::BOARD_RAID_PROGRESSION, $entries);
    }
}
