<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Leaderboard;

use App\Leaderboard\LeaderboardEntryRecord;
use App\Leaderboard\PdoLeaderboardRepository;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * SQLite coverage for the portable snapshot queries. The
 * migration in database/017_leaderboard_snapshots.sql is
 * MariaDB-shaped; the live schema gets its own proof in the
 * integration test.
 */
final class PdoLeaderboardRepositoryTest extends TestCase
{
    public function testReplaceAndListOrdersByScoreThenAchievedAt(): void
    {
        $repository = new PdoLeaderboardRepository($this->sqlitePdo());
        $builtAt = new DateTimeImmutable('2026-12-16 12:00:00', new DateTimeZone('UTC'));

        $repository->replaceBoard('level', [
            $this->entry('level', 11, 'Low', 1000, '2026-01-01 00:00:00'),
            $this->entry('level', 12, 'Tiedlate', 2000, '2026-02-01 00:00:00'),
            $this->entry('level', 13, 'Tiedearly', 2000, '2026-01-15 00:00:00'),
        ], $builtAt);

        $records = $repository->listBoard('level');

        self::assertSame([13, 12, 11], array_map(
            static fn (LeaderboardEntryRecord $record): int => $record->characterGuid,
            $records,
        ));
        self::assertSame('Tiedearly', $records[0]->characterName);
        self::assertSame(2000, $records[0]->score);
        self::assertSame('2026-01-15 00:00:00', $records[0]->achievedAt);
        self::assertSame([], $repository->listBoard('raid_progression'));
        self::assertCount(2, $repository->listBoard('level', 2));
    }

    public function testReplaceOnlyRewritesItsOwnBoard(): void
    {
        $repository = new PdoLeaderboardRepository($this->sqlitePdo());
        $builtAt = new DateTimeImmutable('2026-12-16 12:00:00', new DateTimeZone('UTC'));

        $repository->replaceBoard('level', [$this->entry('level', 11, 'Alpha', 1000, null)], $builtAt);
        $repository->replaceBoard('raid_progression', [$this->entry('raid_progression', 11, 'Alpha', 4000, '2026-01-01 00:00:00')], $builtAt);
        $repository->replaceBoard('level', [$this->entry('level', 12, 'Bravo', 900, null)], $builtAt);

        self::assertSame([12], array_map(
            static fn (LeaderboardEntryRecord $record): int => $record->characterGuid,
            $repository->listBoard('level'),
        ));
        self::assertSame([11], array_map(
            static fn (LeaderboardEntryRecord $record): int => $record->characterGuid,
            $repository->listBoard('raid_progression'),
        ));

        $repository->replaceBoard('level', [], $builtAt);
        self::assertSame([], $repository->listBoard('level'));
        self::assertCount(1, $repository->listBoard('raid_progression'));
    }

    public function testMismatchedBoardAndDuplicateGuidsAreRejectedBeforeWriting(): void
    {
        $repository = new PdoLeaderboardRepository($this->sqlitePdo());
        $builtAt = new DateTimeImmutable('2026-12-16 12:00:00', new DateTimeZone('UTC'));
        $repository->replaceBoard('level', [$this->entry('level', 11, 'Alpha', 1000, null)], $builtAt);

        try {
            $repository->replaceBoard('level', [$this->entry('raid_progression', 12, 'Bravo', 4000, null)], $builtAt);
            self::fail('A mismatched board key must be rejected.');
        } catch (InvalidArgumentException) {
        }

        try {
            $repository->replaceBoard('level', [
                $this->entry('level', 12, 'Bravo', 900, null),
                $this->entry('level', 12, 'Bravoagain', 800, null),
            ], $builtAt);
            self::fail('A repeated character guid must be rejected.');
        } catch (InvalidArgumentException) {
        }

        self::assertSame([11], array_map(
            static fn (LeaderboardEntryRecord $record): int => $record->characterGuid,
            $repository->listBoard('level'),
        ));
    }

    public function testListLimitIsGuarded(): void
    {
        $repository = new PdoLeaderboardRepository($this->sqlitePdo());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Leaderboard listing limit must be between 1 and 100.');

        $repository->listBoard('level', 101);
    }

    private function entry(
        string $boardKey,
        int $guid,
        string $name,
        int $score,
        ?string $achievedAt,
    ): LeaderboardEntryRecord {
        return new LeaderboardEntryRecord(
            boardKey: $boardKey,
            characterGuid: $guid,
            accountId: 100 + $guid,
            guildId: $guid === 11 ? 77 : null,
            characterName: $name,
            score: $score,
            achievedAt: $achievedAt,
        );
    }

    private function sqlitePdo(): PDO
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('The pdo_sqlite driver is not available in this environment.');
        }

        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
        $pdo->exec(
            'CREATE TABLE leaderboard_snapshots ('
            . ' board_key TEXT NOT NULL,'
            . ' character_guid INTEGER NOT NULL,'
            . ' account_id INTEGER NOT NULL,'
            . ' guild_id INTEGER NULL,'
            . ' character_name TEXT NOT NULL,'
            . ' score INTEGER NOT NULL,'
            . ' achieved_at TEXT NULL,'
            . ' built_at TEXT NOT NULL,'
            . ' PRIMARY KEY (board_key, character_guid)'
            . ')',
        );

        return $pdo;
    }
}
