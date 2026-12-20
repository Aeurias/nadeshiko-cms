<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Leaderboard;

use App\Database\ConnectionFactory;
use App\Leaderboard\PdoStaffAccountRepository;
use PDO;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Live proof for the staff lookup against the imported
 * acore_auth_test schema.
 *
 * Skipped unless RUN_DB_INTEGRATION=1. Connects through
 * ConnectionFactory, creates its own account and account_access
 * rows, and deletes them again. The real dump also holds staff
 * rows, so the result is compared with a direct read of the same
 * table.
 */
final class PdoStaffAccountRepositoryIntegrationTest extends TestCase
{
    private ?PDO $authPdo = null;

    private ?int $staffAccountId = null;

    private ?int $playerAccountId = null;

    public function testStaffAccountIdsReadsAccountAccessFromMariaDb(): void
    {
        if (getenv('RUN_DB_INTEGRATION') !== '1') {
            self::markTestSkipped('Set RUN_DB_INTEGRATION=1 to run the database integration test.');
        }

        $this->applyLocalTestDatabaseDefaults();
        $pdo = ConnectionFactory::createAcoreAuthConnection();
        $this->authPdo = $pdo;

        try {
            $staffId = $this->staffAccountId = $this->createAccount(
                $pdo,
                'STAFFIT' . strtoupper(bin2hex(random_bytes(3))),
            );
            $playerId = $this->playerAccountId = $this->createAccount(
                $pdo,
                'PLAYERIT' . strtoupper(bin2hex(random_bytes(3))),
            );

            $access = $pdo->prepare(
                'INSERT INTO account_access (id, gmlevel, RealmID) VALUES (?, ?, ?)',
            );
            $access->bindValue(1, $staffId, PDO::PARAM_INT);
            $access->bindValue(2, 3, PDO::PARAM_INT);
            $access->bindValue(3, -1, PDO::PARAM_INT);
            $access->execute();

            $access->bindValue(1, $staffId, PDO::PARAM_INT);
            $access->bindValue(2, 1, PDO::PARAM_INT);
            $access->bindValue(3, 1, PDO::PARAM_INT);
            $access->execute();

            $access->bindValue(1, $playerId, PDO::PARAM_INT);
            $access->bindValue(2, 0, PDO::PARAM_INT);
            $access->bindValue(3, -1, PDO::PARAM_INT);
            $access->execute();

            $repository = new PdoStaffAccountRepository($pdo);
            $ids = $repository->staffAccountIds();

            self::assertContains($staffId, $ids);
            self::assertNotContains($playerId, $ids);

            $sorted = $ids;
            sort($sorted);
            self::assertSame($sorted, $ids, 'Staff account ids must be ordered.');

            $expectedStatement = $pdo->query(
                'SELECT DISTINCT id FROM account_access WHERE gmlevel > 0 ORDER BY id ASC',
            );
            self::assertNotFalse($expectedStatement);
            $expected = array_map(
                static fn (mixed $value): int => (int) $value,
                $expectedStatement->fetchAll(PDO::FETCH_COLUMN),
            );
            self::assertSame($expected, $ids);
        } finally {
            $this->cleanup();
        }
    }

    /**
     * Fill unset DB_* variables with the local test stack values.
     *
     * Host and credentials only fill variables that are unset or
     * empty, so explicit CI values still win. The account database
     * name is pinned because the app container points at the
     * production-like acore_auth, which the local MariaDB does not
     * have.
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

    private function createAccount(PDO $pdo, string $username): int
    {
        $statement = $pdo->prepare(
            'INSERT INTO account (username, salt, verifier) VALUES (?, ?, ?)',
        );
        $statement->bindValue(1, $username, PDO::PARAM_STR);
        $statement->bindValue(2, str_repeat('s', 32), PDO::PARAM_STR);
        $statement->bindValue(3, str_repeat('v', 32), PDO::PARAM_STR);
        $statement->execute();

        return (int) $pdo->lastInsertId();
    }

    private function cleanup(): void
    {
        $pdo = $this->authPdo;
        if ($pdo === null) {
            return;
        }

        foreach ([$this->staffAccountId, $this->playerAccountId] as $accountId) {
            if ($accountId === null) {
                continue;
            }

            foreach (['account_access', 'account'] as $table) {
                try {
                    $statement = $pdo->prepare('DELETE FROM ' . $table . ' WHERE id = ?');
                    $statement->bindValue(1, $accountId, PDO::PARAM_INT);
                    $statement->execute();
                } catch (Throwable) {
                    // A failed cleanup must not mask the real test result.
                }
            }
        }
    }
}
