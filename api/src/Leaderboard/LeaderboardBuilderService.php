<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Leaderboard;

use App\Characters\BotExclusionService;
use Closure;
use DateTimeImmutable;
use PDO;

/**
 * Orchestrates every leaderboard snapshot build from acore_characters.
 *
 * Snapshots are build-time copies: bot exclusion lists, the staff
 * account set and the characters database are read once per build,
 * the results are written to wow_cms through the snapshot
 * repository, and the boards page never queries the game database.
 * There are no cross-database joins.
 *
 * Board score encoding (documented in database/017):
 * - level: level * LEVEL_SCORE_MULTIPLIER plus totaltime
 *   seconds capped at LEVEL_SCORE_MULTIPLIER - 1, so the
 *   snapshot ordering keeps the level-then-playtime order.
 * - achievement_count: the character_achievement row count.
 * - raid_progression and guild_depth: deepest tier rank times
 *   RAID_TIER_SCORE_MULTIPLIER. The tier is the deepest tier
 *   with a recorded mapped achievement, and achieved_at is the
 *   earliest such achievement date at that tier.
 *
 * Guild depth is honest about its limits: guild membership at
 * the time of an achievement is not recorded anywhere, so the
 * guild board uses current guild_member rows only. It answers
 * 'deepest tier held by a current member', never a fabricated
 * guild first-kill date.
 */
final class LeaderboardBuilderService
{
    public const int CANDIDATE_LIMIT = LeaderboardBuildRules::CANDIDATE_LIMIT;

    public const int BOARD_LIMIT = LeaderboardBuildRules::BOARD_LIMIT;

    public const int LEVEL_SCORE_MULTIPLIER = LeaderboardBuildRules::LEVEL_SCORE_MULTIPLIER;

    public const int RAID_TIER_SCORE_MULTIPLIER = LeaderboardBuildRules::RAID_TIER_SCORE_MULTIPLIER;

    /**
     * @var list<array{key: string, name: string, achievementIds: list<int>}>
     */
    public const array RAID_TIERS = RaidTierCatalog::TIERS;

    /**
     * @param Closure(): DateTimeImmutable $clock
     * @param (Closure(string): void)|null $warn receives one plain line when staff exclusion is skipped
     */
    public function __construct(
        private readonly PDO $charactersPdo,
        private readonly LeaderboardRepositoryInterface $snapshots,
        private readonly BotExclusionService $bots,
        private readonly StaffAccountRepositoryInterface $staff,
        private readonly Closure $clock,
        private readonly ?Closure $warn = null,
    ) {
    }

    /**
     * Rebuild all four boards and return the entry count stored
     * per board key. Bot exclusion sets and the staff account set
     * are fetched once, before any board is built, so a list
     * change mid-build cannot tear a single build.
     *
     * @return array<string, int>
     */
    public function buildAll(): array
    {
        $builtAt = ($this->clock)();
        $exclusions = LeaderboardExclusions::collect($this->bots, $this->staff, $this->warn);
        $raidProgress = (new RaidProgressReader($this->charactersPdo))->readAll();
        $snapshots = new LeaderboardSnapshotWriter($this->snapshots, $builtAt);

        return [
            LeaderboardEntryRecord::BOARD_LEVEL => (new LevelBoardBuilder(
                $this->charactersPdo,
                $snapshots,
                $exclusions,
            ))->build(),
            LeaderboardEntryRecord::BOARD_ACHIEVEMENT_COUNT => (new AchievementCountBoardBuilder(
                $this->charactersPdo,
                $snapshots,
                $exclusions,
            ))->build(),
            LeaderboardEntryRecord::BOARD_RAID_PROGRESSION => (new RaidProgressionBoardBuilder(
                $snapshots,
                $exclusions,
            ))->build($raidProgress),
            LeaderboardEntryRecord::BOARD_GUILD_DEPTH => (new GuildDepthBoardBuilder(
                $snapshots,
                $exclusions,
            ))->build($raidProgress),
        ];
    }

    public static function tierNameForRank(int $tierRank): ?string
    {
        return RaidTierCatalog::nameForRank($tierRank);
    }
}
