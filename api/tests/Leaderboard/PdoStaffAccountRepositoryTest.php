<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Leaderboard;

use App\Leaderboard\PdoStaffAccountRepository;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * SQLite coverage for the staff lookup against an account_access
 * table shaped like the columns the repository reads.
 */
final class PdoStaffAccountRepositoryTest extends TestCase
{
    public function testStaffAccountIdsReturnsOnlyGmlevelAboveZeroOrderedById(): void
    {
        $pdo = $this->sqlitePdo();
        $pdo->exec(
            'CREATE TABLE account_access ('
            . ' id INTEGER NOT NULL, gmlevel INTEGER NOT NULL, RealmID INTEGER NOT NULL,'
            . ' PRIMARY KEY (id, RealmID)'
            . ')',
        );
        $pdo->exec(
            'INSERT INTO account_access (id, gmlevel, RealmID)'
            . ' VALUES (2, 1, -1), (2, 3, 1), (7, 3, -1), (9, 0, -1), (4, 2, -1)',
        );

        $repository = new PdoStaffAccountRepository($pdo);

        self::assertSame([2, 4, 7], $repository->staffAccountIds());
    }

    public function testStaffAccountIdsIsEmptyWithoutStaff(): void
    {
        $pdo = $this->sqlitePdo();
        $pdo->exec(
            'CREATE TABLE account_access ('
            . ' id INTEGER NOT NULL, gmlevel INTEGER NOT NULL, RealmID INTEGER NOT NULL,'
            . ' PRIMARY KEY (id, RealmID)'
            . ')',
        );
        $pdo->exec('INSERT INTO account_access (id, gmlevel, RealmID) VALUES (1, 0, -1), (2, 0, -1)');

        $repository = new PdoStaffAccountRepository($pdo);

        self::assertSame([], $repository->staffAccountIds());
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
}
