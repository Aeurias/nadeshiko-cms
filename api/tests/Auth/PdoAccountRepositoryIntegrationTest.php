<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth;

use App\Auth\GameAccountRecord;
use App\Auth\PdoAccountRepository;
use App\Database\ConnectionFactory;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * MariaDB proof for PdoAccountRepository::searchByUsername.
 *
 * The LIKE escape literal must stay valid under the server's
 * default backslash escaping, and every wildcard in the search
 * text must match literally. A temporary account table shadows
 * the real one for this connection only.
 */
final class PdoAccountRepositoryIntegrationTest extends TestCase
{
    private PDO $pdo;

    private PdoAccountRepository $repository;

    protected function setUp(): void
    {
        if (getenv('RUN_DB_INTEGRATION') !== '1') {
            self::markTestSkipped('Set RUN_DB_INTEGRATION=1 to run the database integration test.');
        }

        $this->pdo = ConnectionFactory::createAcoreAuthConnection();
        $this->pdo->exec('DROP TEMPORARY TABLE IF EXISTS account');
        $this->pdo->exec(
            'CREATE TEMPORARY TABLE account ('
            . ' id INT AUTO_INCREMENT PRIMARY KEY,'
            . ' username VARCHAR(32) NOT NULL,'
            . ' salt BINARY(32) NOT NULL,'
            . ' verifier BINARY(32) NOT NULL'
            . ')',
        );

        $statement = $this->pdo->prepare('INSERT INTO account (username, salt, verifier) VALUES (?, ?, ?)');
        foreach (['player_one', 'player_two', 'playerXone', 'percent%name', 'under_score', 'bang!name', 'back\\slash'] as $username) {
            $statement->bindValue(1, $username, PDO::PARAM_STR);
            $statement->bindValue(2, str_repeat('s', 32), PDO::PARAM_STR);
            $statement->bindValue(3, str_repeat('v', 32), PDO::PARAM_STR);
            $statement->execute();
        }

        $this->repository = new PdoAccountRepository($this->pdo);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->pdo->exec('DROP TEMPORARY TABLE IF EXISTS account');
        }
    }

    public function testSearchMatchesLiteralUnderscoreInsteadOfAnyCharacter(): void
    {
        self::assertSame(['player_one', 'player_two'], $this->usernamesFor('player_'));
    }

    public function testSearchMatchesLiteralPercent(): void
    {
        self::assertSame(['percent%name'], $this->usernamesFor('%'));
    }

    public function testSearchMatchesLiteralEscapeCharacter(): void
    {
        self::assertSame(['bang!name'], $this->usernamesFor('!'));
    }

    public function testSearchMatchesLiteralBackslash(): void
    {
        self::assertSame(['back\\slash'], $this->usernamesFor('\\'));
    }

    public function testPlainSubstringSearchStillMatches(): void
    {
        self::assertSame(['player_one', 'player_two', 'playerXone'], $this->usernamesFor('player'));
    }

    /**
     * @return list<string>
     */
    private function usernamesFor(string $partial): array
    {
        return array_map(
            static fn (GameAccountRecord $record): string => $record->username,
            $this->repository->searchByUsername($partial),
        );
    }
}
