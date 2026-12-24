<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Characters;

use App\Characters\BotBootstrapService;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * SQLite coverage for the operator bot bootstrap.
 *
 * The fixture tables use the column names the service queries on
 * the real characters database: bot_guid on llm_bot_identities
 * and acct on _ahbot_accts.
 */
final class BotBootstrapServiceTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        $this->temporaryFiles = [];

        parent::tearDown();
    }

    public function testCollectFromLlmIdentitiesReturnsDedupedSortedCharacters(): void
    {
        $repository = new RecordingBotExclusionRepository();
        $service = $this->createService($repository);

        self::assertSame([10, 20, 30, 999], $service->collectFromLlmIdentities());
    }

    public function testCollectFromAhbotAccountsReturnsDedupedSortedIds(): void
    {
        $repository = new RecordingBotExclusionRepository();
        $service = $this->createService($repository);

        self::assertSame([100, 300, 500], $service->collectFromAhbotAccounts());
    }

    public function testPreviewReturnsCountsOnlyAndWritesNothing(): void
    {
        $repository = new RecordingBotExclusionRepository();
        $service = $this->createService($repository);
        $playerbotsPath = $this->writePlayerbotFile("9\n7\n9\n");

        self::assertSame(
            [
                'llm_characters' => 0,
                'removed_llm_accounts' => 0,
                'removed_llm_characters' => 0,
                'removed_staff_rows' => 0,
                'ahbot_accounts' => 3,
                'operator_playerbots' => 2,
            ],
            $service->preview($playerbotsPath),
            'Without an auth connection nothing is proven to be a bot, so LLM identities add nothing.',
        );
        self::assertSame(
            [
                'llm_characters' => 0,
                'removed_llm_accounts' => 0,
                'removed_llm_characters' => 0,
                'removed_staff_rows' => 0,
                'ahbot_accounts' => 3,
                'operator_playerbots' => 0,
            ],
            $service->preview(),
        );
        self::assertSame([], $repository->addedAccounts);
        self::assertSame([], $repository->addedCharacters);
    }

    public function testLlmIdentitiesAreFilteredButSignedInAccountsAreNeverExcluded(): void
    {
        $repository = new RecordingBotExclusionRepository();
        $authPdo = $this->authFixture();
        // Account 100 owns characters 10 and 20 and has signed in.
        $authPdo->exec("UPDATE account SET last_login = '2026-12-01 10:00:00' WHERE id = 100");
        $service = $this->createService($repository, $authPdo);

        self::assertSame(2, $service->preview()['llm_characters']);

        $service->apply(null, 'bootstrap-operator');

        self::assertContains(30, $repository->excludedCharacterGuids());
        self::assertNotContains(10, $repository->excludedCharacterGuids());
        self::assertNotContains(20, $repository->excludedCharacterGuids());
    }

    public function testApplyWritesWithSourcesAndTrimmedAddedBy(): void
    {
        $repository = new RecordingBotExclusionRepository();
        $service = $this->createService($repository, $this->authFixture());
        $playerbotsPath = $this->writePlayerbotFile("9\n7\n");

        $counts = $service->apply($playerbotsPath, '  bootstrap-operator  ', true);

        self::assertSame(
            [
                'llm_characters' => 4,
                'removed_llm_accounts' => 0,
                'removed_llm_characters' => 0,
                'removed_staff_rows' => 0,
                'ahbot_accounts' => 3,
                'operator_playerbots' => 2,
            ],
            $counts,
        );
        self::assertSame(
            [
                ['id' => 10, 'source' => 'llm_bot_identities', 'addedBy' => 'bootstrap-operator'],
                ['id' => 20, 'source' => 'llm_bot_identities', 'addedBy' => 'bootstrap-operator'],
                ['id' => 30, 'source' => 'llm_bot_identities', 'addedBy' => 'bootstrap-operator'],
                ['id' => 999, 'source' => 'llm_bot_identities', 'addedBy' => 'bootstrap-operator'],
            ],
            $repository->addedCharacters,
        );
        self::assertSame(
            [
                ['id' => 100, 'source' => '_ahbot_accts', 'addedBy' => 'bootstrap-operator'],
                ['id' => 300, 'source' => '_ahbot_accts', 'addedBy' => 'bootstrap-operator'],
                ['id' => 500, 'source' => '_ahbot_accts', 'addedBy' => 'bootstrap-operator'],
                ['id' => 7, 'source' => 'operator_playerbots', 'addedBy' => 'bootstrap-operator'],
                ['id' => 9, 'source' => 'operator_playerbots', 'addedBy' => 'bootstrap-operator'],
            ],
            $repository->addedAccounts,
        );
    }

    public function testApplyCapsAddedByAt64CharactersAndTurnsBlankIntoNull(): void
    {
        $repository = new RecordingBotExclusionRepository();
        $service = $this->createService($repository, $this->authFixture());

        $service->apply(null, str_repeat('a', 70), true);
        self::assertSame(str_repeat('a', 64), $repository->addedCharacters[0]['addedBy'] ?? null);

        $service->apply(null, '   ', true);
        $lastCharacter = $repository->addedCharacters[count($repository->addedCharacters) - 1] ?? null;
        self::assertNotNull($lastCharacter);
        self::assertNull($lastCharacter['addedBy']);
    }

    public function testCollectPlayerbotIdsFromFileSkipsCommentsAndBlanksAndDedupes(): void
    {
        $repository = new RecordingBotExclusionRepository();
        $service = $this->createService($repository);
        $path = $this->writePlayerbotFile("# confirmed playerbots\n\n 30 \n10\n30\n   # indented comment\n20\n");

        self::assertSame([10, 20, 30], $service->collectPlayerbotIdsFromFile($path));
    }

    public function testCollectPlayerbotIdsFromFileInvalidLineNamesLineNumberOnly(): void
    {
        $repository = new RecordingBotExclusionRepository();
        $service = $this->createService($repository);
        $path = $this->writePlayerbotFile("# comment\n\n10\nnot-a-number\n20\n");

        try {
            $service->collectPlayerbotIdsFromFile($path);
            self::fail('Expected an InvalidArgumentException for an invalid playerbot line.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('line 4', $exception->getMessage());
            self::assertStringNotContainsString('not-a-number', $exception->getMessage());
        }
    }

    public function testCollectPlayerbotIdsFromFileRejectsZero(): void
    {
        $repository = new RecordingBotExclusionRepository();
        $service = $this->createService($repository);
        $path = $this->writePlayerbotFile("0\n");

        try {
            $service->collectPlayerbotIdsFromFile($path);
            self::fail('Expected an InvalidArgumentException for a zero playerbot id.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('line 1', $exception->getMessage());
        }
    }

    public function testCollectPlayerbotIdsFromMissingFileThrows(): void
    {
        $repository = new RecordingBotExclusionRepository();
        $service = $this->createService($repository);
        $path = sys_get_temp_dir() . '/nadeshiko-playerbots-missing-' . bin2hex(random_bytes(8)) . '.csv';

        $this->expectException(InvalidArgumentException::class);

        $service->collectPlayerbotIdsFromFile($path);
    }

    public function testStaffAccountsAndTheirCharactersAreNeverExcluded(): void
    {
        $repository = new RecordingBotExclusionRepository();
        $authPdo = $this->authFixture();
        // Account 100 is staff; account 300 is a regular player.
        $authPdo->exec('INSERT INTO account_access (id, gmlevel, RealmID) VALUES (100, 3, -1), (300, 0, -1)');
        $service = $this->createService($repository, $authPdo);

        self::assertSame(
            [
                'llm_characters' => 2,
                'removed_llm_accounts' => 0,
                'removed_llm_characters' => 0,
                'removed_staff_rows' => 0,
                'ahbot_accounts' => 2,
                'operator_playerbots' => 0,
            ],
            $service->preview(includeLlmIdentities: true),
        );
    }

    public function testStaffAccountsAreFilteredFromAhbotAndOperatorSourcesToo(): void
    {
        $repository = new RecordingBotExclusionRepository();
        $authPdo = $this->authFixture();
        // Account 100 is staff and appears in every source fixture.
        $authPdo->exec('INSERT INTO account_access (id, gmlevel, RealmID) VALUES (100, 3, -1)');
        $service = $this->createService($repository, $authPdo);
        $playerbotsPath = $this->writePlayerbotFile("100\n700\n");

        $counts = $service->apply($playerbotsPath, 'bootstrap-operator');

        self::assertSame(2, $counts['ahbot_accounts']);
        self::assertSame(1, $counts['operator_playerbots']);
        self::assertNotContains(100, $repository->excludedAccountIds());
        self::assertContains(700, $repository->excludedAccountIds());
    }

    public function testApplyRemovesAccountRowsPreviouslySeededFromLlmIdentities(): void
    {
        $repository = new RecordingBotExclusionRepository();
        $repository->addAccount(777, 'llm_bot_identities', 'earlier-run');
        $repository->addAccount(888, '_ahbot_accts', 'earlier-run');
        $service = $this->createService($repository);

        $counts = $service->apply(null, 'bootstrap-operator');

        self::assertSame(1, $counts['removed_llm_accounts']);
        self::assertNotContains(777, $repository->excludedAccountIds());
        self::assertContains(888, $repository->excludedAccountIds());
        // LLM characters are not re-added without the opt-in.
        self::assertSame(0, $counts['llm_characters']);
        self::assertNotContains(10, $repository->excludedCharacterGuids());
    }

    public function testApplyRetiresLlmCharacterRowsUnlessIdentitiesAreIncluded(): void
    {
        $repository = new RecordingBotExclusionRepository();
        $repository->addCharacter(10, 'llm_bot_identities', 'earlier-run');
        $repository->addCharacter(30, 'operator_playerbots', 'earlier-run');
        $service = $this->createService($repository);

        self::assertSame(1, $service->preview(includeLlmIdentities: false)['removed_llm_characters']);

        $counts = $service->apply(null, 'bootstrap-operator', false);

        self::assertSame(1, $counts['removed_llm_characters']);
        self::assertNotContains(10, $repository->excludedCharacterGuids());
        self::assertContains(30, $repository->excludedCharacterGuids());
    }

    public function testApplyRemovesThenReaddsAccountListedByAnAccountLevelSource(): void
    {
        $repository = new RecordingBotExclusionRepository();
        // Account 100 is in the fixture AH bot list too.
        $repository->addAccount(100, 'llm_bot_identities', 'earlier-run');
        $service = $this->createService($repository);

        self::assertSame(1, $service->preview()['removed_llm_accounts']);

        $counts = $service->apply(null, 'bootstrap-operator');

        self::assertSame(1, $counts['removed_llm_accounts']);
        self::assertSame([], $repository->excludedAccountIdsBySource('llm_bot_identities'));
        self::assertContains(100, $repository->excludedAccountIdsBySource('_ahbot_accts'));
    }

    public function testApplyRetiresStaffRowsFromEverySource(): void
    {
        $repository = new RecordingBotExclusionRepository();
        $repository->addAccount(100, '_ahbot_accts', 'earlier-run');
        $repository->addAccount(100, 'operator_playerbots', 'earlier-run');
        // Guid 10 belongs to staff account 100 in the fixture.
        $repository->addCharacter(10, 'llm_bot_identities', 'earlier-run');
        $authPdo = $this->authFixture();
        $authPdo->exec('INSERT INTO account_access (id, gmlevel, RealmID) VALUES (100, 3, -1)');
        $service = $this->createService($repository, $authPdo);

        self::assertSame(2, $service->preview()['removed_staff_rows']);

        $counts = $service->apply(null, 'bootstrap-operator');

        self::assertSame(2, $counts['removed_staff_rows']);
        self::assertNotContains(100, $repository->excludedAccountIds());
        self::assertNotContains(10, $repository->excludedCharacterGuids());
    }

    private function createService(RecordingBotExclusionRepository $repository, ?PDO $authPdo = null): BotBootstrapService
    {
        $pdo = $this->sqlitePdo();
        $this->createSchema($pdo);
        $this->seedRows($pdo);

        return new BotBootstrapService($pdo, $repository, $authPdo);
    }

    /**
     * Auth fixture: staff and account tables, with no one signed in
     * yet (last_login NULL, as playerbot accounts look).
     */
    private function authFixture(): PDO
    {
        $authPdo = $this->sqlitePdo();
        $authPdo->exec('CREATE TABLE account_access (id INTEGER NOT NULL, gmlevel INTEGER NOT NULL, RealmID INTEGER NOT NULL)');
        $authPdo->exec('CREATE TABLE account (id INTEGER PRIMARY KEY, last_login TEXT NULL)');
        $authPdo->exec('INSERT INTO account (id, last_login) VALUES (100, NULL), (300, NULL)');

        return $authPdo;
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
        $pdo->exec('CREATE TABLE characters (guid INTEGER PRIMARY KEY, account INTEGER NOT NULL)');
        $pdo->exec('CREATE TABLE llm_bot_identities (bot_guid INTEGER NOT NULL)');
        $pdo->exec('CREATE TABLE _ahbot_accts (acct INTEGER NOT NULL)');
    }

    private function seedRows(PDO $pdo): void
    {
        $characterStatement = $pdo->prepare('INSERT INTO characters (guid, account) VALUES (?, ?)');
        foreach ([[30, 300], [10, 100], [20, 100], [40, 400]] as [$guid, $accountId]) {
            $characterStatement->bindValue(1, $guid, PDO::PARAM_INT);
            $characterStatement->bindValue(2, $accountId, PDO::PARAM_INT);
            $characterStatement->execute();
        }

        $llmStatement = $pdo->prepare('INSERT INTO llm_bot_identities (bot_guid) VALUES (?)');
        foreach ([30, 10, 20, 10, 999, 30] as $guid) {
            $llmStatement->bindValue(1, $guid, PDO::PARAM_INT);
            $llmStatement->execute();
        }

        $ahbotStatement = $pdo->prepare('INSERT INTO _ahbot_accts (acct) VALUES (?)');
        foreach ([300, 100, 300, 500] as $accountId) {
            $ahbotStatement->bindValue(1, $accountId, PDO::PARAM_INT);
            $ahbotStatement->execute();
        }
    }

    private function writePlayerbotFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'nadeshiko-playerbots-');
        self::assertNotFalse($path);
        $this->temporaryFiles[] = $path;

        $written = file_put_contents($path, $contents);
        self::assertNotFalse($written);

        return $path;
    }
}
