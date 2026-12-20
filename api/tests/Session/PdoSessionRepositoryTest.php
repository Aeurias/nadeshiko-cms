<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Session;

use App\Session\PdoSessionRepository;
use App\Session\SessionRecord;
use DateTimeImmutable;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PdoSessionRepositoryTest extends TestCase
{
    private PDO $pdo;

    private PdoSessionRepository $repository;

    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $this->pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [NoOpRowCountStatement::class]);
        $this->pdo->exec(
            'CREATE TABLE sessions ('
            . ' token_hash TEXT NOT NULL PRIMARY KEY,'
            . ' account_id INTEGER NOT NULL,'
            . ' auth_method TEXT NOT NULL,'
            . ' csrf_hash TEXT NULL,'
            . ' created_at TEXT NOT NULL,'
            . ' last_seen_at TEXT NOT NULL,'
            . ' idle_expires_at TEXT NOT NULL,'
            . ' absolute_expires_at TEXT NOT NULL,'
            . ' step_up_at TEXT NULL,'
            . ' ip_address TEXT NULL,'
            . ' user_agent TEXT NULL,'
            . ' claim_restricted INTEGER NOT NULL DEFAULT 1'
            . ')',
        );
        $this->repository = new PdoSessionRepository($this->pdo);
        $this->now = new DateTimeImmutable('2026-12-16T12:00:00+00:00');
    }

    public function testReplaceSessionConsumesTheOldRowAndKeepsOnlyTheNewOne(): void
    {
        $old = $this->record(str_repeat('a', 64));
        $replacement = $this->record(str_repeat('b', 64));
        $this->repository->create($old);

        $this->repository->replaceSession($replacement, $old->tokenHash);

        self::assertNull($this->repository->findByTokenHash($old->tokenHash));
        $stored = $this->repository->findByTokenHash($replacement->tokenHash);
        self::assertNotNull($stored);
        self::assertSame($replacement->tokenHash, $stored->tokenHash);
    }

    public function testReplaceSessionRefusesAMissingOldRowWithoutInserting(): void
    {
        $replacement = $this->record(str_repeat('b', 64));

        try {
            $this->repository->replaceSession($replacement, str_repeat('a', 64));
            self::fail('Expected replaceSession to reject a missing old row.');
        } catch (RuntimeException $exception) {
            self::assertSame('Session to replace was missing.', $exception->getMessage());
        }

        self::assertNull($this->repository->findByTokenHash($replacement->tokenHash));
    }

    /**
     * SQLite reports a matched but unchanged UPDATE as one row,
     * MariaDB reports zero. Force the MariaDB result on the second
     * same-second touch so the existence re-check is covered here.
     */
    public function testTouchSessionKeepsAValidRowWhenTheUpdateChangesNothing(): void
    {
        $record = $this->record(str_repeat('c', 64));
        $this->repository->create($record);

        $touchAt = $this->now->modify('+60 seconds');
        $idleExpiresAt = $touchAt->modify('+1800 seconds');
        self::assertTrue($this->repository->touchSession($record->tokenHash, $idleExpiresAt, $touchAt));

        NoOpRowCountStatement::$forceNoOp = true;
        try {
            self::assertTrue(
                $this->repository->touchSession($record->tokenHash, $idleExpiresAt, $touchAt),
            );
        } finally {
            NoOpRowCountStatement::$forceNoOp = false;
        }
    }

    private function record(string $tokenHash): SessionRecord
    {
        return new SessionRecord(
            tokenHash: $tokenHash,
            accountId: 42,
            authMethod: 'password',
            csrfTokenHash: null,
            createdAt: $this->now,
            lastActivityAt: $this->now,
            idleExpiresAt: $this->now->modify('+1800 seconds'),
            absoluteExpiresAt: $this->now->modify('+7200 seconds'),
        );
    }
}

final class NoOpRowCountStatement extends PDOStatement
{
    public static bool $forceNoOp = false;

    protected function __construct()
    {
    }

    public function rowCount(): int
    {
        $count = parent::rowCount();
        if ($count === 1 && self::$forceNoOp) {
            self::$forceNoOp = false;

            return 0;
        }

        return $count;
    }
}
