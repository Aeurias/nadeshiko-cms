<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Status;

use App\Characters\BotExclusionRepositoryInterface;
use App\Characters\BotExclusionService;
use App\Status\PdoOnlineCountReader;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;

final class PdoOnlineCountReaderTest extends TestCase
{
    public function testCountsOnlyRowsFlaggedOnline(): void
    {
        $pdo = $this->sqlitePdo();
        $pdo->exec('CREATE TABLE characters (id INTEGER PRIMARY KEY, online INTEGER)');
        $this->insertOnlineFlags($pdo, 'characters', [1, 1, 0, 1, 0, null]);

        self::assertSame(3, (new PdoOnlineCountReader($pdo))->countOnline());
    }

    public function testEmptyTableCountsZero(): void
    {
        $pdo = $this->sqlitePdo();
        $pdo->exec('CREATE TABLE characters (id INTEGER PRIMARY KEY, online INTEGER NOT NULL)');

        self::assertSame(0, (new PdoOnlineCountReader($pdo))->countOnline());
    }

    public function testCustomTableNameIsUsedForTestSchemas(): void
    {
        $pdo = $this->sqlitePdo();
        $pdo->exec('CREATE TABLE characters_test (id INTEGER PRIMARY KEY, online INTEGER NOT NULL)');
        $this->insertOnlineFlags($pdo, 'characters_test', [1, 0, 1]);

        $reader = new PdoOnlineCountReader($pdo, 'characters_test');

        self::assertSame(2, $reader->countOnline());
    }

    public function testSchemaQualifiedTableNameIsAccepted(): void
    {
        $pdo = $this->sqlitePdo();
        $pdo->exec('CREATE TABLE characters (id INTEGER PRIMARY KEY, online INTEGER NOT NULL)');
        $this->insertOnlineFlags($pdo, 'characters', [1, 1]);

        self::assertSame(2, (new PdoOnlineCountReader($pdo, 'main.characters'))->countOnline());
    }

    public function testBotAwareCountRemovesExcludedGuid(): void
    {
        $pdo = $this->sqlitePdo();
        $this->createCharactersTable($pdo);
        $this->insertOnlineCharacter($pdo, guid: 1, accountId: 10, online: 1);
        $this->insertOnlineCharacter($pdo, guid: 2, accountId: 20, online: 1);
        $this->insertOnlineCharacter($pdo, guid: 3, accountId: 30, online: 1);
        $this->insertOnlineCharacter($pdo, guid: 4, accountId: 40, online: 0);

        $reader = new PdoOnlineCountReader(
            $pdo,
            botExclusions: new BotExclusionService(new FakeBotExclusionRepository(
                excludedCharacterGuids: [2],
            )),
        );

        self::assertSame(2, $reader->countOnline());
    }

    public function testBotAwareCountExcludedAccountRemovesAllItsCharacters(): void
    {
        $pdo = $this->sqlitePdo();
        $this->createCharactersTable($pdo);
        $this->insertOnlineCharacter($pdo, guid: 1, accountId: 10, online: 1);
        $this->insertOnlineCharacter($pdo, guid: 2, accountId: 10, online: 1);
        $this->insertOnlineCharacter($pdo, guid: 3, accountId: 20, online: 1);
        $this->insertOnlineCharacter($pdo, guid: 4, accountId: 10, online: 0);

        $reader = new PdoOnlineCountReader(
            $pdo,
            botExclusions: new BotExclusionService(new FakeBotExclusionRepository(
                excludedAccountIds: [10],
            )),
        );

        self::assertSame(1, $reader->countOnline());
    }

    public function testBotAwareCountCountsNonExcludedOnlineCharacters(): void
    {
        $pdo = $this->sqlitePdo();
        $this->createCharactersTable($pdo);
        $this->insertOnlineCharacter($pdo, guid: 1, accountId: 10, online: 1);
        $this->insertOnlineCharacter($pdo, guid: 2, accountId: 20, online: 1);
        $this->insertOnlineCharacter($pdo, guid: 3, accountId: 30, online: 1);
        $this->insertOnlineCharacter($pdo, guid: 4, accountId: 40, online: 0);

        $reader = new PdoOnlineCountReader(
            $pdo,
            botExclusions: new BotExclusionService(new FakeBotExclusionRepository(
                excludedAccountIds: [99],
                excludedCharacterGuids: [999],
            )),
        );

        self::assertSame(3, $reader->countOnline());
    }

    public function testBotAwareCountRemovesRowsExcludedByGuidOrAccount(): void
    {
        $pdo = $this->sqlitePdo();
        $this->createCharactersTable($pdo);
        $this->insertOnlineCharacter($pdo, guid: 1, accountId: 10, online: 1);
        $this->insertOnlineCharacter($pdo, guid: 2, accountId: 20, online: 1);
        $this->insertOnlineCharacter($pdo, guid: 3, accountId: 30, online: 1);
        $this->insertOnlineCharacter($pdo, guid: 4, accountId: 30, online: 1);

        $reader = new PdoOnlineCountReader(
            $pdo,
            botExclusions: new BotExclusionService(new FakeBotExclusionRepository(
                excludedAccountIds: [30],
                excludedCharacterGuids: [2],
            )),
        );

        self::assertSame(1, $reader->countOnline());
    }

    public function testBotAwareCountWithEmptyExclusionListsCountsAllOnlineCharacters(): void
    {
        $pdo = $this->sqlitePdo();
        $this->createCharactersTable($pdo);
        $this->insertOnlineCharacter($pdo, guid: 1, accountId: 10, online: 1);
        $this->insertOnlineCharacter($pdo, guid: 2, accountId: 20, online: 1);
        $this->insertOnlineCharacter($pdo, guid: 3, accountId: 30, online: 0);

        $reader = new PdoOnlineCountReader(
            $pdo,
            botExclusions: new BotExclusionService(new FakeBotExclusionRepository()),
        );

        self::assertSame(2, $reader->countOnline());
    }

    public function testBotAwareCountUsesCustomTableName(): void
    {
        $pdo = $this->sqlitePdo();
        $pdo->exec('CREATE TABLE characters_test (guid INTEGER PRIMARY KEY, account INTEGER NOT NULL, online INTEGER NOT NULL)');
        $this->insertOnlineCharacter($pdo, guid: 1, accountId: 10, online: 1, table: 'characters_test');
        $this->insertOnlineCharacter($pdo, guid: 2, accountId: 20, online: 1, table: 'characters_test');

        $reader = new PdoOnlineCountReader(
            $pdo,
            'characters_test',
            new BotExclusionService(new FakeBotExclusionRepository(
                excludedAccountIds: [20],
            )),
        );

        self::assertSame(1, $reader->countOnline());
    }

    public function testBotAwareCountFetchesEachExclusionSetOncePerCount(): void
    {
        $pdo = $this->sqlitePdo();
        $this->createCharactersTable($pdo);
        $this->insertOnlineCharacter($pdo, guid: 1, accountId: 10, online: 1);

        $repository = new FakeBotExclusionRepository(excludedAccountIds: [99]);
        $reader = new PdoOnlineCountReader($pdo, botExclusions: new BotExclusionService($repository));

        self::assertSame(1, $reader->countOnline());
        self::assertSame(1, $repository->excludedAccountIdsCalls);
        self::assertSame(1, $repository->excludedCharacterGuidsCalls);

        self::assertSame(1, $reader->countOnline());
        self::assertSame(2, $repository->excludedAccountIdsCalls);
        self::assertSame(2, $repository->excludedCharacterGuidsCalls);
    }

    public function testNullBotExclusionServiceUsesLegacyCountPath(): void
    {
        $pdo = $this->sqlitePdo();
        $this->createCharactersTable($pdo);
        $this->insertOnlineCharacter($pdo, guid: 1, accountId: 10, online: 1);
        $this->insertOnlineCharacter($pdo, guid: 2, accountId: 20, online: 1);
        $this->insertOnlineCharacter($pdo, guid: 3, accountId: 30, online: 1);
        $this->insertOnlineCharacter($pdo, guid: 4, accountId: 40, online: 0);

        $reader = new PdoOnlineCountReader($pdo, 'characters', null);

        self::assertSame(3, $reader->countOnline());
    }

    public function testInvalidTableNamesAreRejected(): void
    {
        $pdo = $this->sqlitePdo();

        foreach (['', '1characters', 'characters; DROP TABLE characters', 'a.b.c', 'char acters', 'characters`', "characters\n", "characters\nonline"] as $tableName) {
            try {
                new PdoOnlineCountReader($pdo, $tableName);
                self::fail('Table name must be rejected: ' . $tableName);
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

    private function createCharactersTable(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE characters (guid INTEGER PRIMARY KEY, account INTEGER NOT NULL, online INTEGER NOT NULL)');
    }

    private function insertOnlineCharacter(
        PDO $pdo,
        int $guid,
        int $accountId,
        int $online,
        string $table = 'characters',
    ): void {
        $statement = $pdo->prepare('INSERT INTO ' . $table . ' (guid, account, online) VALUES (?, ?, ?)');
        $statement->bindValue(1, $guid, PDO::PARAM_INT);
        $statement->bindValue(2, $accountId, PDO::PARAM_INT);
        $statement->bindValue(3, $online, PDO::PARAM_INT);
        $statement->execute();
    }

    /**
     * @param list<int|null> $flags
     */
    private function insertOnlineFlags(PDO $pdo, string $table, array $flags): void
    {
        $statement = $pdo->prepare('INSERT INTO ' . $table . ' (online) VALUES (?)');
        foreach ($flags as $flag) {
            if ($flag === null) {
                $statement->bindValue(1, null, PDO::PARAM_NULL);
            } else {
                $statement->bindValue(1, $flag, PDO::PARAM_INT);
            }

            $statement->execute();
        }
    }
}

/**
 * In-memory bot exclusion lists with fixed contents, so bot-aware
 * count tests need no database for the wow_cms lists. Call counts
 * on the list reads let tests prove each set is fetched once.
 */
final class FakeBotExclusionRepository implements BotExclusionRepositoryInterface
{
    /**
     * @var list<int>
     */
    public array $excludedAccountIdList;

    /**
     * @var list<int>
     */
    public array $excludedCharacterGuidList;

    public int $excludedAccountIdsCalls = 0;

    public int $excludedCharacterGuidsCalls = 0;

    /**
     * @param list<int> $excludedAccountIds
     * @param list<int> $excludedCharacterGuids
     */
    public function __construct(array $excludedAccountIds = [], array $excludedCharacterGuids = [])
    {
        $this->excludedAccountIdList = $excludedAccountIds;
        $this->excludedCharacterGuidList = $excludedCharacterGuids;
    }

    public function addAccount(int $accountId, string $source, ?string $addedBy = null): void
    {
        if (!in_array($accountId, $this->excludedAccountIdList, true)) {
            $this->excludedAccountIdList[] = $accountId;
        }
    }

    public function removeAccount(int $accountId): void
    {
        $this->excludedAccountIdList = self::withoutId($this->excludedAccountIdList, $accountId);
    }

    public function isAccountExcluded(int $accountId): bool
    {
        return in_array($accountId, $this->excludedAccountIdList, true);
    }

    public function excludedAccountIds(): array
    {
        $this->excludedAccountIdsCalls++;

        return $this->excludedAccountIdList;
    }

    /**
     * @return list<int>
     */
    public function excludedAccountIdsBySource(string $source): array
    {
        return [];
    }

    public function addCharacter(int $guid, string $source, ?string $addedBy = null): void
    {
        if (!in_array($guid, $this->excludedCharacterGuidList, true)) {
            $this->excludedCharacterGuidList[] = $guid;
        }
    }

    public function removeCharacter(int $guid): void
    {
        $this->excludedCharacterGuidList = self::withoutId($this->excludedCharacterGuidList, $guid);
    }

    public function isCharacterExcluded(int $guid): bool
    {
        return in_array($guid, $this->excludedCharacterGuidList, true);
    }

    public function excludedCharacterGuids(): array
    {
        $this->excludedCharacterGuidsCalls++;

        return $this->excludedCharacterGuidList;
    }

    public function excludedCharacterGuidsBySource(string $source): array
    {
        return [];
    }

    /**
     * @param list<int> $ids
     *
     * @return list<int>
     */
    private static function withoutId(array $ids, int $removedId): array
    {
        $kept = [];
        foreach ($ids as $id) {
            if ($id !== $removedId) {
                $kept[] = $id;
            }
        }

        return $kept;
    }
}
