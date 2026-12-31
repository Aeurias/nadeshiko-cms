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
 * Builds the four boards into snapshots. Exclusions, staff list
 * and game data are read once per build. The boards page only
 * reads snapshots. Score rules are in database/017: level first,
 * then playtime; achievement count; deepest raid tier reached.
 * Guild depth uses current members only, because past membership
 * was never recorded. Do not present it as a first-kill date.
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
