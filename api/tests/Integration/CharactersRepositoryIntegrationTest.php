<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Characters\CharacterRecord;
use App\Characters\PdoCharacterRepository;
use App\Database\ConnectionFactory;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * Live read proof for PdoCharacterRepository against
 * acore_characters_test.
 *
 * Skipped unless RUN_DB_INTEGRATION=1. Read-only: this test writes
 * nothing and cleans up nothing. The fixture account id comes from
 * acore_auth_test by the fixture username in
 * docker/db/init/02-dev-fixtures.sql, and its characters come from
 * that same seed. When the fixture account or its characters are
 * absent, this test skips with a pointer to the seed script
 * instead of failing.
 */
final class CharactersRepositoryIntegrationTest extends TestCase
{
    private const string FIXTURE_USERNAME = 'fixture_user';

    private const int UNKNOWN_ID = 4294967295;

    public function testCharactersRepositoryReadsFixtureCharacters(): void
    {
        if (getenv('RUN_DB_INTEGRATION') !== '1') {
            self::markTestSkipped('Set RUN_DB_INTEGRATION=1 to run the characters repository integration test.');
        }

        $this->applyLocalTestDatabaseDefaults();

        try {
            $fixtureAccountId = $this->fixtureAccountId();
            $characters = new PdoCharacterRepository($this->charactersConnection());
        } catch (PDOException) {
            self::markTestSkipped(
                'Characters test tables are not available. Run scripts/seed-local-fixtures.ps1 first.',
            );
        }

        if ($fixtureAccountId === null) {
            self::markTestSkipped(
                'Fixture account is not seeded. Run scripts/seed-local-fixtures.ps1 first.',
            );
        }

        $listed = $characters->listByAccountId($fixtureAccountId);
        if ($listed === []) {
            self::markTestSkipped(
                'Fixture account has no seeded characters. Run scripts/seed-local-fixtures.ps1 first.',
            );
        }

        $first = $listed[0];

        $found = $characters->findByGuid($first->guid);
        self::assertNotNull($found);
        self::assertSame($first->guid, $found->guid);
        self::assertSame($fixtureAccountId, $found->accountId);
        self::assertSame($first->name, $found->name);
        self::assertSame($first->level, $found->level);
        self::assertSame($first->classId, $found->classId);
        self::assertSame($first->raceId, $found->raceId);
        self::assertSame($first->gender, $found->gender);
        self::assertSame($first->guildId, $found->guildId);
        self::assertSame($first->online, $found->online);
        self::assertSame($first->totalTimeSeconds, $found->totalTimeSeconds);

        self::assertNull($characters->findByGuid(self::UNKNOWN_ID));

        $byExactName = $characters->findByName($first->name);
        self::assertNotNull($byExactName);
        self::assertSame($first->guid, $byExactName->guid);
        self::assertSame($first->name, $byExactName->name);

        $byName = $characters->findByName(strtolower($first->name));
        self::assertNotNull($byName);
        self::assertSame($first->guid, $byName->guid);
        self::assertNull($characters->findByName('zzzz-no-such-name'));

        self::assertSame([], $characters->guildRoster(self::UNKNOWN_ID));
        if ($first->guildId !== null) {
            $rosterGuids = array_map(
                static fn (CharacterRecord $record): int => $record->guid,
                $characters->guildRoster($first->guildId),
            );
            self::assertContains($first->guid, $rosterGuids);
        }
    }

    /**
     * Look the fixture account id up by username on the auth test
     * database. Only the id leaves this helper; nothing is printed.
     */
    private function fixtureAccountId(): ?int
    {
        $this->pinAcoreDatabaseName('acore_auth_test');
        $pdo = ConnectionFactory::createAcoreAuthConnection();

        $statement = $pdo->prepare('SELECT id FROM account WHERE username = ?');
        $statement->bindValue(1, self::FIXTURE_USERNAME, PDO::PARAM_STR);
        $statement->execute();

        $id = $statement->fetchColumn();
        if ($id === false) {
            return null;
        }

        if (!is_int($id) && !is_string($id)) {
            self::fail('Looking up the fixture account did not return a number.');
        }

        return (int) $id;
    }

    /**
     * ConnectionFactory has no characters connection factory method,
     * so this pins the characters test database name onto the auth
     * connection settings and builds the connection through the
     * factory. The local development user holds grants on both
     * test databases.
     */
    private function charactersConnection(): PDO
    {
        $this->pinAcoreDatabaseName('acore_characters_test');

        return ConnectionFactory::createAcoreAuthConnection();
    }

    private function pinAcoreDatabaseName(string $databaseName): void
    {
        putenv('DB_ACORE_AUTH_NAME=' . $databaseName);
        $_ENV['DB_ACORE_AUTH_NAME'] = $databaseName;
        $_SERVER['DB_ACORE_AUTH_NAME'] = $databaseName;
    }

    /**
     * Fill unset DB_* variables with the local test stack values.
     *
     * This mirrors ZeroDumpFixturesTest. Host and credentials only
     * fill variables that are unset or empty, so explicit CI values
     * still win. Database names get pinned per connection by
     * pinAcoreDatabaseName(), so a previous test cannot leak the
     * wrong schema into this one.
     */
    private function applyLocalTestDatabaseDefaults(): void
    {
        $defaults = [
            'DB_ACORE_AUTH_HOST' => 'db',
            'DB_ACORE_AUTH_PORT' => '3306',
            'DB_ACORE_AUTH_USER' => 'wow_cms_dev',
            'DB_ACORE_AUTH_PASS' => 'dev-only-change-me',
        ];

        foreach ($defaults as $name => $value) {
            $current = getenv($name);
            if ($current === false || $current === '') {
                putenv($name . '=' . $value);
                $_ENV[$name] = $value;
                $_SERVER[$name] = $value;
            }
        }
    }
}
