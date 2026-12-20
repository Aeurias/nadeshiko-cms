<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Tool;

use App\Tool\PdoToolAuditRepository;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * SQLite coverage for the portable queries. The migration in
 * database/010_tool_audit.sql is MariaDB-shaped; the live
 * schema gets its own proof against the local MariaDB.
 */
final class PdoToolAuditRepositoryTest extends TestCase
{
    public function testRecordAndListForActorRoundTripNewestFirst(): void
    {
        $pdo = $this->sqlitePdo();
        $this->createSchema($pdo);
        $repository = new PdoToolAuditRepository($pdo);

        $firstId = $repository->record(
            42,
            'character.unstuck',
            'Testname',
            null,
            true,
            null,
            new DateTimeImmutable('2026-12-16 12:00:00', new DateTimeZone('UTC')),
        );
        $secondId = $repository->record(
            42,
            'send.items',
            'Testname',
            1234,
            false,
            'App\\Tool\\ToolCommandException',
            new DateTimeImmutable('2026-12-16 13:00:00', new DateTimeZone('UTC')),
        );
        $repository->record(
            99,
            'character.unstuck',
            'Othername',
            null,
            true,
            null,
            new DateTimeImmutable('2026-12-16 14:00:00', new DateTimeZone('UTC')),
        );

        self::assertSame(1, $firstId);
        self::assertSame(2, $secondId);

        $records = $repository->listForActor(42);

        self::assertCount(2, $records);
        self::assertSame($secondId, $records[0]->id);
        self::assertSame('send.items', $records[0]->tool);
        self::assertSame(1234, $records[0]->itemId);
        self::assertFalse($records[0]->success);
        self::assertSame('App\\Tool\\ToolCommandException', $records[0]->errorClass);
        self::assertSame('2026-12-16 13:00:00', $records[0]->createdAt->format('Y-m-d H:i:s'));
        self::assertSame('UTC', $records[0]->createdAt->getTimezone()->getName());

        self::assertSame($firstId, $records[1]->id);
        self::assertTrue($records[1]->success);
        self::assertNull($records[1]->itemId);
        self::assertNull($records[1]->errorClass);

        self::assertCount(1, $repository->listForActor(99));
        self::assertSame([], $repository->listForActor(12345));
    }

    public function testListLimitIsAppliedAndGuarded(): void
    {
        $pdo = $this->sqlitePdo();
        $this->createSchema($pdo);
        $repository = new PdoToolAuditRepository($pdo);

        for ($index = 0; $index < 3; $index++) {
            $repository->record(
                42,
                'character.unstuck',
                'Testname',
                null,
                true,
                null,
                new DateTimeImmutable('2026-12-16 12:00:00', new DateTimeZone('UTC')),
            );
        }

        self::assertCount(2, $repository->listForActor(42, 2));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Tool audit listing limit must be between 1 and 200.');

        $repository->listForActor(42, 201);
    }

    public function testZeroLimitIsGuarded(): void
    {
        $repository = new PdoToolAuditRepository($this->sqlitePdo());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Tool audit listing limit must be between 1 and 200.');

        $repository->listForActor(42, 0);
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
        $pdo->exec(
            'CREATE TABLE tool_audit ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT,'
            . ' actor_account_id INTEGER NOT NULL,'
            . ' tool TEXT NOT NULL,'
            . ' character_name TEXT NULL,'
            . ' item_id INTEGER NULL,'
            . ' success INTEGER NOT NULL,'
            . ' error_class TEXT NULL,'
            . ' created_at TEXT NOT NULL'
            . ')',
        );
    }
}
