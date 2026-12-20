<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Leaderboard;

use App\Characters\BotExclusionService;
use App\Leaderboard\AchievementCountBoardBuilder;
use App\Leaderboard\LeaderboardBuildRules;
use App\Leaderboard\LeaderboardEntryRecord;
use App\Leaderboard\LeaderboardExclusions;
use App\Leaderboard\LeaderboardSnapshotWriter;
use App\Leaderboard\LevelBoardBuilder;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * SQLite coverage for the candidate batches of the level and
 * achievement count boards.
 *
 * The SQL candidate limit is a page size, not the board size: a
 * page made entirely of excluded characters must not end the
 * build. The fixtures put every excluded character ahead of every
 * eligible one in the board ordering, so a single limited query
 * would return an empty or short board.
 */
final class BoardBuilderExclusionBatchTest extends TestCase
{
    private const int EXCLUDED_GUIDS_START = 1;

    private const int ELIGIBLE_GUIDS_START = 501;

    private const int EXCLUDED_ACCOUNT_ID_START = 1000;

    public function testLevelBoardFillsTheBoardFromLaterBatchesWhenTheFirstBatchIsExcluded(): void
    {
        $pdo = $this->sqlitePdo();
        $this->createSchema($pdo);
        $this->seedLevelCharacters($pdo, excluded: 500, eligible: 120);

        $snapshots = new FakeLeaderboardRepository();
        $count = (new LevelBoardBuilder(
            $pdo,
            $this->snapshotWriter($snapshots),
            $this->exclusions(500),
        ))->build();

        self::assertSame(LeaderboardBuildRules::BOARD_LIMIT, $count);
        $entries = $snapshots->boards[LeaderboardEntryRecord::BOARD_LEVEL] ?? [];
        self::assertCount(LeaderboardBuildRules::BOARD_LIMIT, $entries);
        self::assertSame(
            range(self::ELIGIBLE_GUIDS_START, self::ELIGIBLE_GUIDS_START + LeaderboardBuildRules::BOARD_LIMIT - 1),
            array_map(static fn (LeaderboardEntryRecord $entry): int => $entry->characterGuid, $entries),
        );
    }

    public function testLevelBoardStopsAtTheEndOfTheSourceWhenFewEligibleRowsRemain(): void
    {
        $pdo = $this->sqlitePdo();
        $this->createSchema($pdo);
        $this->seedLevelCharacters($pdo, excluded: 500, eligible: 20);

        $snapshots = new FakeLeaderboardRepository();
        $count = (new LevelBoardBuilder(
            $pdo,
            $this->snapshotWriter($snapshots),
            $this->exclusions(500),
        ))->build();

        self::assertSame(20, $count);
        self::assertCount(20, $snapshots->boards[LeaderboardEntryRecord::BOARD_LEVEL] ?? []);
    }

    public function testLevelBoardPagesWithoutSkippingOrDuplicatingARow(): void
    {
        $pdo = $this->sqlitePdo();
        $this->createSchema($pdo);
        $this->seedLevelCharacters($pdo, excluded: 250, eligible: 350);

        $snapshots = new FakeLeaderboardRepository();
        $count = (new LevelBoardBuilder(
            $pdo,
            $this->snapshotWriter($snapshots),
            $this->exclusions(250),
        ))->build();

        self::assertSame(LeaderboardBuildRules::BOARD_LIMIT, $count);
        self::assertSame(
            range(self::ELIGIBLE_GUIDS_START, self::ELIGIBLE_GUIDS_START + LeaderboardBuildRules::BOARD_LIMIT - 1),
            array_map(
                static fn (LeaderboardEntryRecord $entry): int => $entry->characterGuid,
                $snapshots->boards[LeaderboardEntryRecord::BOARD_LEVEL] ?? [],
            ),
        );
    }

    public function testAchievementCountBoardFillsTheBoardFromLaterBatchesWhenTheFirstBatchIsExcluded(): void
    {
        $pdo = $this->sqlitePdo();
        $this->createSchema($pdo);
        $this->seedAchievementCharacters($pdo, excluded: 500, eligible: 120);

        $snapshots = new FakeLeaderboardRepository();
        $count = (new AchievementCountBoardBuilder(
            $pdo,
            $this->snapshotWriter($snapshots),
            $this->exclusions(500),
        ))->build();

        self::assertSame(LeaderboardBuildRules::BOARD_LIMIT, $count);
        $entries = $snapshots->boards[LeaderboardEntryRecord::BOARD_ACHIEVEMENT_COUNT] ?? [];
        self::assertCount(LeaderboardBuildRules::BOARD_LIMIT, $entries);
        self::assertSame(
            range(self::ELIGIBLE_GUIDS_START, self::ELIGIBLE_GUIDS_START + LeaderboardBuildRules::BOARD_LIMIT - 1),
            array_map(static fn (LeaderboardEntryRecord $entry): int => $entry->characterGuid, $entries),
        );
    }

    private function snapshotWriter(FakeLeaderboardRepository $snapshots): LeaderboardSnapshotWriter
    {
        return new LeaderboardSnapshotWriter(
            $snapshots,
            new DateTimeImmutable('2026-12-16 12:00:00', new DateTimeZone('UTC')),
        );
    }

    private function exclusions(int $excludedAccounts): LeaderboardExclusions
    {
        $bots = new FakeBotExclusionRepository();
        $bots->excludedAccountIds = range(
            self::EXCLUDED_ACCOUNT_ID_START,
            self::EXCLUDED_ACCOUNT_ID_START + $excludedAccounts - 1,
        );

        return LeaderboardExclusions::collect(
            new BotExclusionService($bots),
            new FakeStaffAccountRepository(),
            null,
        );
    }

    private function seedLevelCharacters(PDO $pdo, int $excluded, int $eligible): void
    {
        for ($index = 0; $index < $excluded; $index++) {
            $this->insertCharacter(
                $pdo,
                guid: self::EXCLUDED_GUIDS_START + $index,
                accountId: self::EXCLUDED_ACCOUNT_ID_START + $index,
                level: 80,
            );
        }

        for ($index = 0; $index < $eligible; $index++) {
            $this->insertCharacter(
                $pdo,
                guid: self::ELIGIBLE_GUIDS_START + $index,
                accountId: 9000 + $index,
                level: 70,
            );
        }
    }

    private function seedAchievementCharacters(PDO $pdo, int $excluded, int $eligible): void
    {
        for ($index = 0; $index < $excluded; $index++) {
            $guid = self::EXCLUDED_GUIDS_START + $index;
            $this->insertCharacter($pdo, guid: $guid, accountId: self::EXCLUDED_ACCOUNT_ID_START + $index, level: 80);
            $this->insertAchievements($pdo, $guid, 5);
        }

        for ($index = 0; $index < $eligible; $index++) {
            $guid = self::ELIGIBLE_GUIDS_START + $index;
            $this->insertCharacter($pdo, guid: $guid, accountId: 9000 + $index, level: 80);
            $this->insertAchievements($pdo, $guid, 2);
        }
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

    private function insertCharacter(PDO $pdo, int $guid, int $accountId, int $level): void
    {
        $statement = $pdo->prepare(
            'INSERT INTO characters (guid, account, name, level, totaltime) VALUES (?, ?, ?, ?, ?)',
        );
        $statement->bindValue(1, $guid, PDO::PARAM_INT);
        $statement->bindValue(2, $accountId, PDO::PARAM_INT);
        $statement->bindValue(3, 'Character' . $guid, PDO::PARAM_STR);
        $statement->bindValue(4, $level, PDO::PARAM_INT);
        $statement->bindValue(5, 0, PDO::PARAM_INT);
        $statement->execute();
    }

    private function insertAchievements(PDO $pdo, int $guid, int $count): void
    {
        $statement = $pdo->prepare(
            'INSERT INTO character_achievement (guid, achievement, date) VALUES (?, ?, ?)',
        );
        for ($achievement = 1; $achievement <= $count; $achievement++) {
            $statement->bindValue(1, $guid, PDO::PARAM_INT);
            $statement->bindValue(2, $achievement, PDO::PARAM_INT);
            $statement->bindValue(3, 1_700_000_000, PDO::PARAM_INT);
            $statement->execute();
        }
    }
}
