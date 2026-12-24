<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Characters;

use App\Characters\HumanAccountGuard;
use PDO;
use PHPUnit\Framework\TestCase;

final class HumanAccountGuardTest extends TestCase
{
    public function testCharactersOnSignedInAccountsAreDropped(): void
    {
        $characters = $this->sqlite();
        $characters->exec('CREATE TABLE characters (guid INTEGER PRIMARY KEY, account INTEGER NOT NULL)');
        $characters->exec('INSERT INTO characters (guid, account) VALUES (10, 100), (20, 200), (30, 300)');
        $auth = $this->sqlite();
        $auth->exec('CREATE TABLE account (id INTEGER PRIMARY KEY, last_login TEXT NULL)');
        // 100 has signed in; 200 never has; 300 has no account row.
        $auth->exec("INSERT INTO account (id, last_login) VALUES (100, '2026-12-01 10:00:00'), (200, NULL)");

        self::assertSame(
            [20, 30],
            (new HumanAccountGuard($characters, $auth))->charactersOnNeverSignedInAccounts([10, 20, 30]),
        );
    }

    public function testWithoutAnAuthConnectionNothingIsProvenABot(): void
    {
        $characters = $this->sqlite();
        $characters->exec('CREATE TABLE characters (guid INTEGER PRIMARY KEY, account INTEGER NOT NULL)');
        $characters->exec('INSERT INTO characters (guid, account) VALUES (10, 100)');

        self::assertSame(
            [],
            (new HumanAccountGuard($characters))->charactersOnNeverSignedInAccounts([10]),
        );
    }

    public function testUnknownCharacterRowsAreDropped(): void
    {
        $characters = $this->sqlite();
        $characters->exec('CREATE TABLE characters (guid INTEGER PRIMARY KEY, account INTEGER NOT NULL)');
        $auth = $this->sqlite();
        $auth->exec('CREATE TABLE account (id INTEGER PRIMARY KEY, last_login TEXT NULL)');

        self::assertSame(
            [],
            (new HumanAccountGuard($characters, $auth))->charactersOnNeverSignedInAccounts([99]),
        );
    }

    private function sqlite(): PDO
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('The pdo_sqlite driver is not available in this environment.');
        }

        return new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
    }
}
