<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Leaderboard;

use App\Characters\BotExclusionService;
use App\Leaderboard\LeaderboardBuilderService;
use App\Leaderboard\LeaderboardEntryRecord;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * SQLite coverage for the builder against an in-memory
 * characters database shaped like the columns the builder
 * actually reads. Achievements are seeded from the shipped
 * RAID_TIERS mapping, so the fixture cannot drift from the
 * mapping under test.
 */
final class LeaderboardBuilderServiceTest extends TestCase
{
    private const int TIER1_TIME = 1_700_000_000;

    private const int TIER2_TIME = 1_710_000_000;

    private const int TIER4_TIME = 1_720_000_000;

    private const int BOT_TIER4_TIME = 1_700_500_000;

    public function testRaidTierNamesFollowShallowToDeepOrder(): void
    {
        self::assertSame(
            'Naxxramas, Eye of Eternity, Obsidian Sanctum and Onyxia',
            LeaderboardBuilderService::tierNameForRank(1),
        );
        self::assertSame('Ulduar', LeaderboardBuilderService::tierNameForRank(2));
        self::assertSame('Trial of the Crusader', LeaderboardBuilderService::tierNameForRank(3));
        self::assertSame('Icecrown Citadel', LeaderboardBuilderService::tierNameForRank(4));
        self::assertNull(LeaderboardBuilderService::tierNameForRank(5));
        self::assertNull(LeaderboardBuilderService::tierNameForRank(0));
    }

    public function testBuildAllRanksEveryBoardWithoutBotExclusions(): void
    {
        [$builder, $snapshots] = $this->makeBuilder(new FakeBotExclusionRepository());

        $counts = $builder->buildAll();

        self::assertSame(
            [
                LeaderboardEntryRecord::BOARD_LEVEL => 5,
                LeaderboardEntryRecord::BOARD_ACHIEVEMENT_COUNT => 4,
                LeaderboardEntryRecord::BOARD_RAID_PROGRESSION => 4,
                LeaderboardEntryRecord::BOARD_GUILD_DEPTH => 2,
            ],
            $counts,
        );
        self::assertCount(4, $snapshots->builtAts);
        foreach ($snapshots->builtAts as $builtAt) {
            self::assertSame('2026-12-16 12:00:00', $builtAt->format('Y-m-d H:i:s'));
        }

        $level = $snapshots->boards[LeaderboardEntryRecord::BOARD_LEVEL] ?? [];
        self::assertSame(['Botty', 'Alpha', 'Bravo', 'Delta', 'Charlie'], array_map(
            static fn (LeaderboardEntryRecord $entry): string => $entry->characterName,
            $level,
        ));
        self::assertSame(
            80 * LeaderboardBuilderService::LEVEL_SCORE_MULTIPLIER + 99_999,
            $level[0]->score,
        );
        self::assertSame(88, $level[0]->guildId);
        self::assertSame(
            80 * LeaderboardBuilderService::LEVEL_SCORE_MULTIPLIER + 7200,
            $level[1]->score,
        );
        self::assertSame(77, $level[1]->guildId);
        self::assertNull($level[1]->achievedAt);

        $achievements = $snapshots->boards[LeaderboardEntryRecord::BOARD_ACHIEVEMENT_COUNT] ?? [];
        self::assertSame(['Charlie', 'Alpha'], array_map(
            static fn (LeaderboardEntryRecord $entry): string => $entry->characterName,
            array_slice($achievements, 0, 2),
        ));
        self::assertSame(5, $achievements[0]->score);
        self::assertSame(3, $achievements[1]->score);
        self::assertNull($achievements[0]->guildId);

        $raid = $snapshots->boards[LeaderboardEntryRecord::BOARD_RAID_PROGRESSION] ?? [];
        self::assertSame(['Botty', 'Alpha', 'Bravo', 'Charlie'], array_map(
            static fn (LeaderboardEntryRecord $entry): string => $entry->characterName,
            $raid,
        ));
        self::assertSame([4000, 4000, 2000, 1000], array_map(
            static fn (LeaderboardEntryRecord $entry): int => $entry->score,
            $raid,
        ));
        self::assertSame(gmdate('Y-m-d H:i:s', self::BOT_TIER4_TIME), $raid[0]->achievedAt);
        self::assertSame(gmdate('Y-m-d H:i:s', self::TIER4_TIME), $raid[1]->achievedAt);
        self::assertSame(gmdate('Y-m-d H:i:s', self::TIER2_TIME), $raid[2]->achievedAt);
        self::assertSame(88, $raid[0]->guildId);
        self::assertNull($raid[3]->guildId);

        $guilds = $snapshots->boards[LeaderboardEntryRecord::BOARD_GUILD_DEPTH] ?? [];
        self::assertSame([88, 77], array_map(
            static fn (LeaderboardEntryRecord $entry): ?int => $entry->guildId,
            $guilds,
        ));
        self::assertSame(['Botty', 'Alpha'], array_map(
            static fn (LeaderboardEntryRecord $entry): string => $entry->characterName,
            $guilds,
        ));
        self::assertSame([4000, 4000], array_map(
            static fn (LeaderboardEntryRecord $entry): int => $entry->score,
            $guilds,
        ));
    }

    public function testBuildAllExcludesBotsByGuidAndByAccount(): void
    {
        $bots = new FakeBotExclusionRepository();
        $bots->excludedGuids = [3];
        $bots->excludedAccountIds = [13];
        [$builder, $snapshots] = $this->makeBuilder($bots);

        $counts = $builder->buildAll();

        self::assertSame(3, $counts[LeaderboardEntryRecord::BOARD_LEVEL]);
        self::assertSame(2, $counts[LeaderboardEntryRecord::BOARD_ACHIEVEMENT_COUNT]);
        self::assertSame(2, $counts[LeaderboardEntryRecord::BOARD_RAID_PROGRESSION]);
        self::assertSame(1, $counts[LeaderboardEntryRecord::BOARD_GUILD_DEPTH]);

        $raid = $snapshots->boards[LeaderboardEntryRecord::BOARD_RAID_PROGRESSION] ?? [];
        self::assertSame(['Alpha', 'Bravo'], array_map(
            static fn (LeaderboardEntryRecord $entry): string => $entry->characterName,
            $raid,
        ));

        $guilds = $snapshots->boards[LeaderboardEntryRecord::BOARD_GUILD_DEPTH] ?? [];
        self::assertSame([77], array_map(
            static fn (LeaderboardEntryRecord $entry): ?int => $entry->guildId,
            $guilds,
        ));
        self::assertSame('Alpha', $guilds[0]->characterName);
    }

    public function testBuildAllExcludesStaffAccountsFromEveryBoard(): void
    {
        $staff = new FakeStaffAccountRepository();
        $staff->ids = [10];
        [$builder, $snapshots] = $this->makeBuilder(new FakeBotExclusionRepository(), $staff);

        $counts = $builder->buildAll();

        self::assertSame(4, $counts[LeaderboardEntryRecord::BOARD_LEVEL]);
        self::assertSame(3, $counts[LeaderboardEntryRecord::BOARD_ACHIEVEMENT_COUNT]);
        self::assertSame(3, $counts[LeaderboardEntryRecord::BOARD_RAID_PROGRESSION]);
        self::assertSame(2, $counts[LeaderboardEntryRecord::BOARD_GUILD_DEPTH]);

        self::assertSame(
            ['Botty', 'Bravo', 'Delta', 'Charlie'],
            self::boardNames($snapshots->boards[LeaderboardEntryRecord::BOARD_LEVEL] ?? []),
        );
        self::assertSame(
            ['Botty', 'Bravo', 'Charlie'],
            self::boardNames($snapshots->boards[LeaderboardEntryRecord::BOARD_RAID_PROGRESSION] ?? []),
        );
        self::assertSame(
            ['Botty', 'Bravo'],
            self::boardNames($snapshots->boards[LeaderboardEntryRecord::BOARD_GUILD_DEPTH] ?? []),
        );
        self::assertSame(
            [88, 77],
            array_map(
                static fn (LeaderboardEntryRecord $entry): ?int => $entry->guildId,
                $snapshots->boards[LeaderboardEntryRecord::BOARD_GUILD_DEPTH] ?? [],
            ),
        );

        foreach ($snapshots->boards as $entries) {
            self::assertNotContains('Alpha', self::boardNames($entries));
        }
    }

    public function testBuildAllKeepsBotExclusionsAlongsideStaffExclusions(): void
    {
        $bots = new FakeBotExclusionRepository();
        $bots->excludedGuids = [3];
        $bots->excludedAccountIds = [13];
        $staff = new FakeStaffAccountRepository();
        $staff->ids = [10];
        [$builder, $snapshots] = $this->makeBuilder($bots, $staff);

        $counts = $builder->buildAll();

        self::assertSame(2, $counts[LeaderboardEntryRecord::BOARD_LEVEL]);
        self::assertSame(1, $counts[LeaderboardEntryRecord::BOARD_ACHIEVEMENT_COUNT]);
        self::assertSame(1, $counts[LeaderboardEntryRecord::BOARD_RAID_PROGRESSION]);
        self::assertSame(1, $counts[LeaderboardEntryRecord::BOARD_GUILD_DEPTH]);

        self::assertSame(
            ['Bravo', 'Delta'],
            self::boardNames($snapshots->boards[LeaderboardEntryRecord::BOARD_LEVEL] ?? []),
        );

        foreach ($snapshots->boards as $entries) {
            $names = self::boardNames($entries);
            self::assertNotContains('Alpha', $names);
            self::assertNotContains('Botty', $names);
            self::assertNotContains('Charlie', $names);
        }
    }

    public function testBuildAllContinuesWithoutStaffExclusionWhenTheLookupFails(): void
    {
        $staff = new FakeStaffAccountRepository();
        $staff->failure = new RuntimeException('auth database unreachable');
        $warnings = [];
        [$builder, $snapshots] = $this->makeBuilder(
            new FakeBotExclusionRepository(),
            $staff,
            static function (string $message) use (&$warnings): void {
                $warnings[] = $message;
            },
        );

        $counts = $builder->buildAll();

        self::assertSame(
            [
                LeaderboardEntryRecord::BOARD_LEVEL => 5,
                LeaderboardEntryRecord::BOARD_ACHIEVEMENT_COUNT => 4,
                LeaderboardEntryRecord::BOARD_RAID_PROGRESSION => 4,
                LeaderboardEntryRecord::BOARD_GUILD_DEPTH => 2,
            ],
            $counts,
        );
        self::assertContains(
            'Alpha',
            self::boardNames($snapshots->boards[LeaderboardEntryRecord::BOARD_LEVEL] ?? []),
        );
        self::assertSame(
            ['Leaderboard build: staff exclusion skipped (RuntimeException).'],
            $warnings,
        );
    }

    /**
     * @param list<LeaderboardEntryRecord> $entries
     *
     * @return list<string>
     */
    private static function boardNames(array $entries): array
    {
        return array_map(
            static fn (LeaderboardEntryRecord $entry): string => $entry->characterName,
            $entries,
        );
    }

    /**
     * @return array{LeaderboardBuilderService, FakeLeaderboardRepository}
     */
    private function makeBuilder(
        FakeBotExclusionRepository $bots,
        ?FakeStaffAccountRepository $staff = null,
        ?Closure $warn = null,
    ): array {
        $pdo = $this->sqlitePdo();
        $this->createSchema($pdo);
        $this->seedCharacters($pdo);

        $snapshots = new FakeLeaderboardRepository();
        $now = new DateTimeImmutable('2026-12-16 12:00:00', new DateTimeZone('UTC'));
        $builder = new LeaderboardBuilderService(
            $pdo,
            $snapshots,
            new BotExclusionService($bots),
            $staff ?? new FakeStaffAccountRepository(),
            static fn (): DateTimeImmutable => $now,
            $warn,
        );

        return [$builder, $snapshots];
    }

    private function seedCharacters(PDO $pdo): void
    {
        $this->insertCharacter($pdo, guid: 1, accountId: 10, name: 'Alpha', level: 80, totalTimeSeconds: 7200);
        $this->insertCharacter($pdo, guid: 2, accountId: 11, name: 'Bravo', level: 80, totalTimeSeconds: 3600);
        $this->insertCharacter($pdo, guid: 3, accountId: 12, name: 'Botty', level: 80, totalTimeSeconds: 99_999);
        $this->insertCharacter($pdo, guid: 4, accountId: 13, name: 'Charlie', level: 79, totalTimeSeconds: 72000);
        $this->insertCharacter($pdo, guid: 5, accountId: 14, name: 'Delta', level: 80, totalTimeSeconds: 100);

        $this->insertGuildMember($pdo, guildId: 77, guid: 1);
        $this->insertGuildMember($pdo, guildId: 77, guid: 2);
        $this->insertGuildMember($pdo, guildId: 88, guid: 3);
        $this->insertGuildMember($pdo, guildId: 88, guid: 5);

        $tier1 = self::tierAchievementId(1);
        $tier2 = self::tierAchievementId(2);
        $tier4 = self::tierAchievementId(4);

        $this->insertAchievement($pdo, guid: 1, achievementId: $tier1, date: self::TIER1_TIME);
        $this->insertAchievement($pdo, guid: 1, achievementId: $tier4, date: self::TIER4_TIME);
        $this->insertAchievement($pdo, guid: 1, achievementId: 9001, date: self::TIER1_TIME);

        $this->insertAchievement($pdo, guid: 2, achievementId: $tier2, date: self::TIER2_TIME);

        $this->insertAchievement($pdo, guid: 3, achievementId: $tier4, date: self::BOT_TIER4_TIME);

        $this->insertAchievement($pdo, guid: 4, achievementId: $tier1, date: self::TIER1_TIME);
        foreach ([9002, 9003, 9004, 9005] as $genericId) {
            $this->insertAchievement($pdo, guid: 4, achievementId: $genericId, date: self::TIER1_TIME);
        }
    }

    private static function tierAchievementId(int $tierRank): int
    {
        foreach (LeaderboardBuilderService::RAID_TIERS as $index => $tier) {
            if ($index + 1 === $tierRank) {
                return $tier['achievementIds'][0];
            }
        }

        throw new LogicException('Unknown tier rank ' . $tierRank . '.');
    }

    private function sqlitePdo(): PDO
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('The pdo_sqlite driver is not available in this environment.');
        }

        return new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
    }

    private function createSchema(PDO $pdo): void
    {
        $pdo->exec(
            'CREATE TABLE characters ('
            . ' guid INTEGER PRIMARY KEY,'
            . ' account INTEGER NOT NULL,'
            . ' name TEXT NOT NULL,'
            . ' level INTEGER NOT NULL,'
            . ' totaltime INTEGER NOT NULL'
            . ')',
        );
        $pdo->exec(
            'CREATE TABLE guild_member ('
            . ' guildid INTEGER NOT NULL,'
            . ' guid INTEGER PRIMARY KEY,'
            . ' rank INTEGER NOT NULL'
            . ')',
        );
        $pdo->exec(
            'CREATE TABLE character_achievement ('
            . ' guid INTEGER NOT NULL,'
            . ' achievement INTEGER NOT NULL,'
            . ' date INTEGER NOT NULL'
            . ')',
        );
    }

    private function insertCharacter(
        PDO $pdo,
        int $guid,
        int $accountId,
        string $name,
        int $level,
        int $totalTimeSeconds,
    ): void {
        $statement = $pdo->prepare(
            'INSERT INTO characters (guid, account, name, level, totaltime)'
            . ' VALUES (?, ?, ?, ?, ?)',
        );
        $statement->bindValue(1, $guid, PDO::PARAM_INT);
        $statement->bindValue(2, $accountId, PDO::PARAM_INT);
        $statement->bindValue(3, $name, PDO::PARAM_STR);
        $statement->bindValue(4, $level, PDO::PARAM_INT);
        $statement->bindValue(5, $totalTimeSeconds, PDO::PARAM_INT);
        $statement->execute();
    }

    private function insertGuildMember(PDO $pdo, int $guildId, int $guid): void
    {
        $statement = $pdo->prepare('INSERT INTO guild_member (guildid, guid, rank) VALUES (?, ?, 0)');
        $statement->bindValue(1, $guildId, PDO::PARAM_INT);
        $statement->bindValue(2, $guid, PDO::PARAM_INT);
        $statement->execute();
    }

    private function insertAchievement(PDO $pdo, int $guid, int $achievementId, int $date): void
    {
        $statement = $pdo->prepare(
            'INSERT INTO character_achievement (guid, achievement, date) VALUES (?, ?, ?)',
        );
        $statement->bindValue(1, $guid, PDO::PARAM_INT);
        $statement->bindValue(2, $achievementId, PDO::PARAM_INT);
        $statement->bindValue(3, $date, PDO::PARAM_INT);
        $statement->execute();
    }
}
