<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\PdoAccountRepository;
use App\Auth\Srp6Verifier;
use App\Database\ConnectionFactory;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * Live proof for the zero-dump fixtures in
 * docker/db/init/02-dev-fixtures.sql.
 *
 * Skipped unless RUN_DB_INTEGRATION=1. The fixture account and
 * characters come from the init SQL on a fresh volume, or from
 * scripts/seed-local-fixtures.ps1 on an existing volume. When the
 * fixture tables or the fixture account are absent, this test
 * skips with a pointer to that script instead of failing.
 */
final class ZeroDumpFixturesTest extends TestCase
{
    private const string FIXTURE_USERNAME = 'fixture_user';

    private const string FIXTURE_PASSWORD = 'FixturePass1';

    public function testFixtureTablesAreQueryableAndFixturePasswordVerifies(): void
    {
        if (getenv('RUN_DB_INTEGRATION') !== '1') {
            self::markTestSkipped('Set RUN_DB_INTEGRATION=1 to run the zero-dump fixtures test.');
        }

        $this->applyLocalTestDatabaseDefaults();

        try {
            $pdo = ConnectionFactory::createAcoreAuthConnection();
            $accounts = new PdoAccountRepository($pdo);
            $fixture = $accounts->findByUsername(self::FIXTURE_USERNAME);
            $characterCount = self::countCharacters($pdo);
        } catch (PDOException) {
            self::markTestSkipped(
                'Fixture tables are not available. Run scripts/seed-local-fixtures.ps1 first.',
            );
        }

        if ($fixture === null) {
            self::markTestSkipped(
                'Fixture account is not seeded. Run scripts/seed-local-fixtures.ps1 first.',
            );
        }

        self::assertGreaterThan(0, $fixture->id);
        self::assertSame(32, strlen($fixture->salt), 'Fixture salt must be 32 raw bytes.');
        self::assertSame(32, strlen($fixture->verifier), 'Fixture verifier must be 32 raw bytes.');
        self::assertGreaterThanOrEqual(1, $characterCount, 'The characters table must be queryable.');

        self::assertTrue(
            Srp6Verifier::verify(
                self::FIXTURE_USERNAME,
                self::FIXTURE_PASSWORD,
                $fixture->salt,
                $fixture->verifier,
            ),
            'The fixture password must verify against the fixture row.',
        );
        self::assertFalse(
            Srp6Verifier::verify(
                self::FIXTURE_USERNAME,
                'FixturePass2',
                $fixture->salt,
                $fixture->verifier,
            ),
            'A wrong password must not verify against the fixture row.',
        );
    }

    /**
     * Count characters on the same server through the auth
     * connection. ConnectionFactory has no characters connection,
     * and the development user holds grants on both test
     * databases, so one qualified query proves the table exists
     * and is queryable.
     */
    private static function countCharacters(PDO $pdo): int
    {
        $statement = $pdo->prepare('SELECT COUNT(*) FROM acore_characters_test.characters');
        $statement->execute();
        $count = $statement->fetchColumn();

        if (!is_int($count) && !is_string($count)) {
            self::fail('Counting fixture characters did not return a number.');
        }

        return (int) $count;
    }

    /**
     * Fill unset DB_* variables with the local test stack values.
     *
     * This mirrors PdoRepositoriesIntegrationTest. The app
     * container sets production-like database names that do not
     * exist in the local MariaDB container, so this test pins the
     * local test database name by design. Host and credentials
     * only fill variables that are unset or empty, so explicit CI
     * values still win. The password is the placeholder from
     * docker/db/init/01-create-test-databases.sql.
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

        putenv('DB_ACORE_AUTH_NAME=acore_auth_test');
        $_ENV['DB_ACORE_AUTH_NAME'] = 'acore_auth_test';
        $_SERVER['DB_ACORE_AUTH_NAME'] = 'acore_auth_test';
    }
}
