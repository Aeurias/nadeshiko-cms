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
use App\Database\ConnectionFactory;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * MariaDB proof for PdoCharacterRepository::searchGuildsByName.
 *
 * The LIKE escape literal must stay valid under the server's
 * default backslash escaping, and every wildcard in the search
 * text must match literally. Temporary guild, guild_member and
 * characters tables shadow the real ones for this connection only.
 */
final class PdoCharacterRepositoryIntegrationTest extends TestCase
{
    private PDO $pdo;

    private PdoCharacterRepository $repository;

    protected function setUp(): void
    {
        if (getenv('RUN_DB_INTEGRATION') !== '1') {
            self::markTestSkipped('Set RUN_DB_INTEGRATION=1 to run the database integration test.');
        }

        $this->pdo = ConnectionFactory::createAcoreCharactersConnection();
        $this->pdo->exec('DROP TEMPORARY TABLE IF EXISTS guild');
        $this->pdo->exec('DROP TEMPORARY TABLE IF EXISTS guild_member');
        $this->pdo->exec('DROP TEMPORARY TABLE IF EXISTS characters');
        $this->pdo->exec(
            'CREATE TEMPORARY TABLE guild ('
            . ' guildid INT PRIMARY KEY,'
            . ' name VARCHAR(64) NOT NULL,'
            . ' leaderguid INT NOT NULL'
            . ')',
        );
        $this->pdo->exec(
            'CREATE TEMPORARY TABLE guild_member ('
            . ' guildid INT NOT NULL,'
            . ' guid INT NOT NULL'
            . ')',
        );
        $this->pdo->exec(
            'CREATE TEMPORARY TABLE characters ('
            . ' guid INT PRIMARY KEY,'
            . ' account INT NOT NULL,'
            . ' name VARCHAR(64) NOT NULL DEFAULT \'\','
            . ' level INT NOT NULL DEFAULT 0,'
            . ' class INT NOT NULL DEFAULT 0,'
            . ' race INT NOT NULL DEFAULT 0,'
            . ' gender INT NOT NULL DEFAULT 0,'
            . ' online INT NOT NULL DEFAULT 0,'
            . ' zone INT NOT NULL DEFAULT 0,'
            . ' map INT NOT NULL DEFAULT 0,'
            . ' position_x FLOAT NOT NULL DEFAULT 0,'
            . ' position_y FLOAT NOT NULL DEFAULT 0,'
            . ' totaltime INT NOT NULL DEFAULT 0'
            . ')',
        );

        $guilds = [
            [1, 'Silver Dragons', 201],
            [2, 'Silver Wolves', 202],
            [3, 'Under_score Guild', 203],
            [4, '100% Guild', 204],
            [5, 'Bang! Guild', 205],
            [6, 'Back\\slash Guild', 206],
        ];
        $insertGuild = $this->pdo->prepare('INSERT INTO guild (guildid, name, leaderguid) VALUES (?, ?, ?)');
        $insertLeader = $this->pdo->prepare('INSERT INTO characters (guid, account) VALUES (?, ?)');
        $insertMember = $this->pdo->prepare('INSERT INTO guild_member (guildid, guid) VALUES (?, ?)');
        foreach ($guilds as [$guildId, $name, $leaderGuid]) {
            $insertGuild->bindValue(1, $guildId, PDO::PARAM_INT);
            $insertGuild->bindValue(2, $name, PDO::PARAM_STR);
            $insertGuild->bindValue(3, $leaderGuid, PDO::PARAM_INT);
            $insertGuild->execute();

            $insertLeader->bindValue(1, $leaderGuid, PDO::PARAM_INT);
            $insertLeader->bindValue(2, 500 + $guildId, PDO::PARAM_INT);
            $insertLeader->execute();

            $insertMember->bindValue(1, $guildId, PDO::PARAM_INT);
            $insertMember->bindValue(2, $leaderGuid, PDO::PARAM_INT);
            $insertMember->execute();
        }

        $insertMember->bindValue(1, 1, PDO::PARAM_INT);
        $insertMember->bindValue(2, 301, PDO::PARAM_INT);
        $insertMember->execute();

        $this->repository = new PdoCharacterRepository($this->pdo);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->pdo->exec('DROP TEMPORARY TABLE IF EXISTS guild');
            $this->pdo->exec('DROP TEMPORARY TABLE IF EXISTS guild_member');
            $this->pdo->exec('DROP TEMPORARY TABLE IF EXISTS characters');
        }
    }

    public function testSearchMatchesLiteralUnderscoreInsteadOfAnyCharacter(): void
    {
        self::assertSame(['Under_score Guild'], $this->namesFor('_'));
    }

    public function testSearchMatchesLiteralPercent(): void
    {
        self::assertSame(['100% Guild'], $this->namesFor('%'));
    }

    public function testSearchMatchesLiteralEscapeCharacter(): void
    {
        self::assertSame(['Bang! Guild'], $this->namesFor('!'));
    }

    public function testSearchMatchesLiteralBackslash(): void
    {
        self::assertSame(['Back\\slash Guild'], $this->namesFor('\\'));
    }

    public function testPlainSubstringSearchStillMatches(): void
    {
        self::assertSame(['Back\\slash Guild'], $this->namesFor('slash'));
    }

    public function testSearchKeepsMemberCountOrderAndLeaderAccount(): void
    {
        $guilds = $this->repository->searchGuildsByName('Silver');

        self::assertSame(
            ['Silver Dragons', 'Silver Wolves'],
            array_map(static fn (array $guild): string => $guild['name'], $guilds),
        );
        self::assertSame(
            [2, 1],
            array_map(static fn (array $guild): int => $guild['memberCount'], $guilds),
        );
        self::assertSame(501, $guilds[0]['leaderAccountId']);
    }

    public function testListOnlineReturnsOnlyOnlineRowsOrderedByLevelThenName(): void
    {
        $this->insertCharacter(1, 'Zulu', 30, 1);
        $this->insertCharacter(2, 'Alpha', 30, 1);
        $this->insertCharacter(3, 'Offline', 99, 0);
        $this->insertCharacter(4, 'Beta', 60, 1);

        $records = $this->repository->listOnline(10);

        self::assertSame(
            ['Beta', 'Alpha', 'Zulu'],
            array_map(static fn (CharacterRecord $record): string => $record->name, $records),
        );
        self::assertSame([60, 30, 30], array_map(static fn (CharacterRecord $record): int => $record->level, $records));
    }

    public function testListOnlineAllReturnsEveryOnlineRowInTheSameOrder(): void
    {
        $insert = $this->pdo->prepare(
            'INSERT INTO characters (guid, account, name, level, class, race, gender, online, totaltime) VALUES (?, 100, ?, 30, 1, 1, 0, 1, 0)',
        );
        for ($i = 1; $i <= 205; $i++) {
            $insert->bindValue(1, 1000 + $i, PDO::PARAM_INT);
            $insert->bindValue(2, sprintf('Online%03d', $i), PDO::PARAM_STR);
            $insert->execute();
        }
        $this->insertCharacter(2000, 'Offline', 99, 0);

        $records = $this->repository->listOnlineAll();

        self::assertCount(205, $records);
        self::assertSame('Online001', $records[0]->name);
        self::assertSame('Online205', $records[204]->name);
        self::assertSame(
            array_map(static fn (CharacterRecord $record): string => $record->name, $this->repository->listOnline(200)),
            array_map(static fn (CharacterRecord $record): string => $record->name, array_slice($records, 0, 200)),
        );
    }

    public function testListOnlineHonoursTheLimit(): void
    {
        $this->insertCharacter(1, 'Alpha', 10, 1);
        $this->insertCharacter(2, 'Beta', 20, 1);
        $this->insertCharacter(3, 'Gamma', 30, 1);

        self::assertSame(
            ['Gamma', 'Beta'],
            array_map(
                static fn (CharacterRecord $record): string => $record->name,
                $this->repository->listOnline(2),
            ),
        );
    }

    public function testListOnlineRejectsAZeroLimit(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->repository->listOnline(0);
    }

    public function testListOnlineRejectsALimitAboveTwoHundred(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->repository->listOnline(201);
    }

    private function insertCharacter(int $guid, string $name, int $level, int $online): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO characters (guid, account, name, level, class, race, gender, online, totaltime)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        );
        $statement->bindValue(1, $guid, PDO::PARAM_INT);
        $statement->bindValue(2, 100, PDO::PARAM_INT);
        $statement->bindValue(3, $name, PDO::PARAM_STR);
        $statement->bindValue(4, $level, PDO::PARAM_INT);
        $statement->bindValue(5, 1, PDO::PARAM_INT);
        $statement->bindValue(6, 1, PDO::PARAM_INT);
        $statement->bindValue(7, 0, PDO::PARAM_INT);
        $statement->bindValue(8, $online, PDO::PARAM_INT);
        $statement->bindValue(9, 0, PDO::PARAM_INT);
        $statement->execute();
    }

    /**
     * @return list<string>
     */
    private function namesFor(string $query): array
    {
        return array_map(
            static fn (array $guild): string => $guild['name'],
            $this->repository->searchGuildsByName($query),
        );
    }
}
