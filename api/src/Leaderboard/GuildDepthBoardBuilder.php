<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Leaderboard;

/**
 * Builds current-member guild depth: for each current guild, the
 * deepest tier held by any non-excluded current member.
 *
 * Guild membership at the time of an achievement is not recorded
 * anywhere, so this uses current guild_member rows only. It answers
 * 'deepest tier held by a current member', never a fabricated guild
 * first-kill date. The stored row carries that member's guid and name,
 * because the snapshot key is (board, character); the handler groups
 * rows by guild_id, and there is exactly one row per guild.
 */
final class GuildDepthBoardBuilder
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
        $bestByGuild = [];
        foreach ($raidProgress as $progress) {
            $guildId = $progress->guildId;
            if ($guildId === null) {
                continue;
            }

            if ($this->exclusions->excludes($progress->accountId, $progress->guid)) {
                continue;
            }

            $current = $bestByGuild[$guildId] ?? null;
            if ($current === null || $progress->isDeeperOrEarlier($current)) {
                $bestByGuild[$guildId] = $progress;
            }
        }

        $candidates = array_values($bestByGuild);
        usort(
            $candidates,
            static function (RaidProgressRecord $left, RaidProgressRecord $right): int {
                $order = RaidProgressRecord::compareDepth($left, $right);

                return $order !== 0 ? $order : $left->guildId <=> $right->guildId;
            },
        );

        $entries = [];
        foreach (array_slice($candidates, 0, LeaderboardBuildRules::BOARD_LIMIT) as $progress) {
            $entries[] = $progress->toEntry(
                LeaderboardEntryRecord::BOARD_GUILD_DEPTH,
                LeaderboardBuildRules::RAID_TIER_SCORE_MULTIPLIER,
            );
        }

        return $this->snapshots->replace(LeaderboardEntryRecord::BOARD_GUILD_DEPTH, $entries);
    }
}
