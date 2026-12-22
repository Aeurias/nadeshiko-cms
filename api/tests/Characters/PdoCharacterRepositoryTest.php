<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Characters;

use App\Characters\CharacterRecord;
use App\Characters\PdoCharacterRepository;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * SQLite coverage for the portable queries.
 *
 * findByName() is not exercised here: it pins a MariaDB collation
 * that SQLite cannot resolve. The integration test covers that
 * lookup against MariaDB instead.
 */
final class PdoCharacterRepositoryTest extends TestCase
{
    public function testListByAccountIdOrdersByLevelThenNameAndCapsAtFifty(): void
    {
        $pdo = $this->sqlitePdo();
        $this->createSchema($pdo);
        $repository = new PdoCharacterRepository($pdo);

        $this->insertCharacter($pdo, guid: 12, accountId: 42, name: 'Bravo', level: 10);
        $this->insertCharacter($pdo, guid: 11, accountId: 42, name: 'Alpha', level: 10);
        $this->insertCharacter($pdo, guid: 10, accountId: 42, name: 'Charlie', level: 80);
        $this->insertCharacter($pdo, guid: 13, accountId: 99, name: 'Otheraccount', level: 90);

        $records = $repository->listByAccountId(42);

        self::assertSame(['Charlie', 'Alpha', 'Bravo'], array_map(
            static fn (CharacterRecord $record): string => $record->name,
            $records,
        ));
        self::assertSame([], $repository->listByAccountId(12345));

        for ($guid = 100; $guid < 155; $guid++) {
            $this->insertCharacter($pdo, guid: $guid, accountId: 77, name: 'Bulk' . $guid, level: 1);
        }

        $capped = $repository->listByAccountId(77);

        self::assertCount(PdoCharacterRepository::LIST_BY_ACCOUNT_LIMIT, $capped);
    }

    public function testFindByGuidRoundTripsAndUnknownGuidIsNull(): void
    {
        $pdo = $this->sqlitePdo();
        $this->createSchema($pdo);
        $repository = new PdoCharacterRepository($pdo);

        $this->insertCharacter(
            $pdo,
            guid: 900001,
            accountId: 42,
            name: 'Fixtureone',
            level: 80,
            classId: 1,
            raceId: 1,
            gender: 0,
            online: 1,
            totalTimeSeconds: 3600,
        );
        $this->insertGuildMember($pdo, guildId: 7, guid: 900001);

        $record = $repository->findByGuid(900001);

        self::assertNotNull($record);
        self::assertSame(900001, $record->guid);
        self::assertSame(42, $record->accountId);
        self::assertSame('Fixtureone', $record->name);
        self::assertSame(80, $record->level);
        self::assertSame(1, $record->classId);
        self::assertSame(1, $record->raceId);
        self::assertSame(0, $record->gender);
        self::assertSame(7, $record->guildId);
        self::assertNull($record->guildRank);
        self::assertTrue($record->online);
        self::assertSame(3600, $record->totalTimeSeconds);

        self::assertNull($repository->findByGuid(424242));
    }

    public function testRecordsOutsideAGuildHaveNullGuildId(): void
    {
        $pdo = $this->sqlitePdo();
        $this->createSchema($pdo);
        $repository = new PdoCharacterRepository($pdo);

        $this->insertCharacter($pdo, guid: 21, accountId: 42, name: 'Guildless', level: 5);

        $record = $repository->findByGuid(21);

        self::assertNotNull($record);
        self::assertNull($record->guildId);
    }

    public function testGuildRosterJoinsMembershipAndUnknownGuildIsEmpty(): void
    {
        $pdo = $this->sqlitePdo();
        $this->createSchema($pdo);
        $repository = new PdoCharacterRepository($pdo);

        $this->insertCharacter($pdo, guid: 31, accountId: 42, name: 'Lowrank', level: 10);
        $this->insertCharacter($pdo, guid: 32, accountId: 43, name: 'Highrank', level: 60);
        $this->insertCharacter($pdo, guid: 33, accountId: 44, name: 'Outsider', level: 99);
        $this->insertGuildMember($pdo, guildId: 7, guid: 31, rank: 4);
        $this->insertGuildMember($pdo, guildId: 7, guid: 32, rank: 0);
        $this->insertGuildMember($pdo, guildId: 8, guid: 33, rank: 2);

        $roster = $repository->guildRoster(7);

        self::assertSame(['Highrank', 'Lowrank'], array_map(
            static fn (CharacterRecord $record): string => $record->name,
            $roster,
        ));
        foreach ($roster as $member) {
            self::assertSame(7, $member->guildId);
        }
        self::assertSame([0, 4], array_map(
            static fn (CharacterRecord $record): ?int => $record->guildRank,
            $roster,
        ));
        self::assertSame(['Guild Master', 'Raider'], array_map(
            static fn (CharacterRecord $record): ?string => $record->guildRankName,
            $roster,
        ));

        self::assertSame([], $repository->guildRoster(4294967295));
    }

    public function testListAchievementsByGuidOrdersNewestFirstAndCapsAtLimit(): void
    {
        $pdo = $this->sqlitePdo();
        $this->createSchema($pdo);
        $repository = new PdoCharacterRepository($pdo);

        $this->insertAchievement($pdo, guid: 31, achievement: 6, date: 1700000000);
        $this->insertAchievement($pdo, guid: 31, achievement: 123, date: 1700000100);
        $this->insertAchievement($pdo, guid: 31, achievement: 456, date: 1699999900);
        $this->insertAchievement($pdo, guid: 32, achievement: 999, date: 1700000200);

        self::assertSame([
            ['achievement' => 123, 'created_at' => '1700000100'],
            ['achievement' => 6, 'created_at' => '1700000000'],
            ['achievement' => 456, 'created_at' => '1699999900'],
        ], $repository->listAchievementsByGuid(31));

        self::assertSame([
            ['achievement' => 123, 'created_at' => '1700000100'],
            ['achievement' => 6, 'created_at' => '1700000000'],
        ], $repository->listAchievementsByGuid(31, 2));

        self::assertSame([], $repository->listAchievementsByGuid(424242));
    }

    public function testListAchievementsByGuidRejectsLimitOutsideRange(): void
    {
        $pdo = $this->sqlitePdo();
        $this->createSchema($pdo);
        $repository = new PdoCharacterRepository($pdo);

        foreach ([0, -1, 501] as $limit) {
            try {
                $repository->listAchievementsByGuid(31, $limit);
                self::fail('Achievement limit outside 1 to 500 must be rejected: ' . $limit);
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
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

    public function testSearchGuildsByNamePartialMatchesOrderedByMembersWithEscapedWildcards(): void
    {
        $pdo = $this->sqlitePdo();
        $this->createSchema($pdo);
        $pdo->exec('CREATE TABLE guild (guildid INTEGER PRIMARY KEY, name TEXT NOT NULL, leaderguid INTEGER NOT NULL)');
        $repository = new PdoCharacterRepository($pdo);

        $this->insertCharacter($pdo, guid: 201, accountId: 501, name: 'Dragleader', level: 80);
        $this->insertCharacter($pdo, guid: 202, accountId: 502, name: 'Wolfleader', level: 80);
        $this->insertCharacter($pdo, guid: 203, accountId: 503, name: 'Eagleleader', level: 80);
        $this->insertCharacter($pdo, guid: 204, accountId: 504, name: 'Clubowner', level: 80);
        $pdo->exec(
            "INSERT INTO guild (guildid, name, leaderguid) VALUES "
            . "(1, 'Silver Dragons', 201), (2, 'Silver Wolves', 202), (3, 'Golden Eagles', 203), (4, '100% Club', 204)",
        );
        $pdo->exec(
            'INSERT INTO guild_member (guildid, guid, rank) VALUES '
            . '(1, 201, 0), (1, 301, 1), (1, 302, 2), (2, 202, 0), '
            . '(3, 203, 0), (3, 401, 1), (3, 402, 2), (3, 403, 3), (3, 404, 4)',
        );

        $found = $repository->searchGuildsByName('silver');

        self::assertSame(
            ['Silver Dragons', 'Silver Wolves'],
            array_map(static fn (array $guild): string => $guild['name'], $found),
        );
        self::assertSame(
            [3, 1],
            array_map(static fn (array $guild): int => $guild['memberCount'], $found),
        );
        self::assertSame(501, $found[0]['leaderAccountId']);
        self::assertSame(
            ['100% Club'],
            array_map(
                static fn (array $guild): string => $guild['name'],
                $repository->searchGuildsByName('100%'),
            ),
        );

        $this->expectException(InvalidArgumentException::class);
        $repository->searchGuildsByName('silver', 0);
    }

    public function testAtLoginFlagsRoundTrip(): void
    {
        $pdo = $this->sqlitePdo();
        $this->createSchema($pdo);
        $repository = new PdoCharacterRepository($pdo);

        $this->insertCharacter($pdo, guid: 12, accountId: 42, name: 'Bravo', level: 10, atLogin: 65);

        $record = $repository->findByGuid(12);
        self::assertNotNull($record);
        self::assertSame(65, $record->atLogin);
    }

    private function createSchema(PDO $pdo): void
    {
        $pdo->exec(
            'CREATE TABLE characters ('
            . ' guid INTEGER PRIMARY KEY,'
            . ' account INTEGER NOT NULL,'
            . ' name TEXT NOT NULL,'
            . ' race INTEGER NOT NULL,'
            . ' class INTEGER NOT NULL,'
            . ' gender INTEGER NOT NULL,'
            . ' level INTEGER NOT NULL,'
            . ' online INTEGER NOT NULL,'
            . ' totaltime INTEGER NOT NULL,'
            . ' at_login INTEGER NOT NULL DEFAULT 0'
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
            'CREATE TABLE guild_rank ('
            . ' guildid INTEGER NOT NULL,'
            . ' rid INTEGER NOT NULL,'
            . ' rname TEXT NOT NULL'
            . ')',
        );
        $pdo->exec("INSERT INTO guild_rank VALUES (7, 0, 'Guild Master'), (7, 4, 'Raider')");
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
        int $classId = 1,
        int $raceId = 1,
        int $gender = 0,
        int $online = 0,
        int $totalTimeSeconds = 0,
        int $atLogin = 0,
    ): void {
        $statement = $pdo->prepare(
            'INSERT INTO characters (guid, account, name, race, class, gender, level, online, totaltime, at_login)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        );
        $statement->bindValue(1, $guid, PDO::PARAM_INT);
        $statement->bindValue(2, $accountId, PDO::PARAM_INT);
        $statement->bindValue(3, $name, PDO::PARAM_STR);
        $statement->bindValue(4, $raceId, PDO::PARAM_INT);
        $statement->bindValue(5, $classId, PDO::PARAM_INT);
        $statement->bindValue(6, $gender, PDO::PARAM_INT);
        $statement->bindValue(7, $level, PDO::PARAM_INT);
        $statement->bindValue(8, $online, PDO::PARAM_INT);
        $statement->bindValue(9, $totalTimeSeconds, PDO::PARAM_INT);
        $statement->bindValue(10, $atLogin, PDO::PARAM_INT);
        $statement->execute();
    }

    private function insertGuildMember(PDO $pdo, int $guildId, int $guid, int $rank = 0): void
    {
        $statement = $pdo->prepare('INSERT INTO guild_member (guildid, guid, rank) VALUES (?, ?, ?)');
        $statement->bindValue(1, $guildId, PDO::PARAM_INT);
        $statement->bindValue(2, $guid, PDO::PARAM_INT);
        $statement->bindValue(3, $rank, PDO::PARAM_INT);
        $statement->execute();
    }

    private function insertAchievement(PDO $pdo, int $guid, int $achievement, int $date): void
    {
        $statement = $pdo->prepare(
            'INSERT INTO character_achievement (guid, achievement, date) VALUES (?, ?, ?)',
        );
        $statement->bindValue(1, $guid, PDO::PARAM_INT);
        $statement->bindValue(2, $achievement, PDO::PARAM_INT);
        $statement->bindValue(3, $date, PDO::PARAM_INT);
        $statement->execute();
    }
}
