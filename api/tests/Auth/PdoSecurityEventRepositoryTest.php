<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth;

use App\Auth\PdoSecurityEventRepository;
use App\Auth\SecurityEventRecord;
use App\Auth\SecurityEventType;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * SQLite proof for PdoSecurityEventRepository keyset paging.
 *
 * Rows written by a newer release may carry event types this
 * build does not know. They are skipped from the returned page,
 * but paging must still advance past them so older known events
 * are never omitted from an export.
 */
final class PdoSecurityEventRepositoryTest extends TestCase
{
    private const string UNKNOWN_EVENT_TYPE = 'event_from_a_newer_writer';

    private PDO $pdo;

    private PdoSecurityEventRepository $repository;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $this->pdo->exec(
            'CREATE TABLE security_events ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT,'
            . ' account_id INTEGER NULL,'
            . ' canonical_username TEXT NULL,'
            . ' event_type TEXT NOT NULL,'
            . ' auth_method TEXT NULL,'
            . ' ip_address TEXT NULL,'
            . ' user_agent TEXT NULL,'
            . ' created_at TEXT NOT NULL'
            . ')',
        );
        $this->repository = new PdoSecurityEventRepository($this->pdo);
    }

    public function testPagingSkipsUnknownTypesAndStillReturnsOlderKnownEvents(): void
    {
        $this->insertEvent(42, SecurityEventType::LoginSuccess->value, '2026-09-03 12:00:00');
        $this->insertEvent(42, SecurityEventType::Logout->value, '2026-09-03 12:00:01');
        $this->insertEvent(42, self::UNKNOWN_EVENT_TYPE, '2026-09-03 12:00:02');
        $this->insertEvent(42, self::UNKNOWN_EVENT_TYPE, '2026-09-03 12:00:03');
        $this->insertEvent(99, SecurityEventType::PasskeyRegistered->value, '2026-09-03 12:00:04');

        $page = $this->repository->listForAccountAfter(42, 2);

        self::assertSame(
            [SecurityEventType::Logout, SecurityEventType::LoginSuccess],
            $this->eventTypes($page),
        );
    }

    public function testCursorPagingWalksPastUnknownRowsWithoutOmittingKnownEvents(): void
    {
        $this->insertEvent(42, SecurityEventType::LoginSuccess->value, '2026-09-03 12:00:00');
        $this->insertEvent(42, self::UNKNOWN_EVENT_TYPE, '2026-09-03 12:00:01');
        $this->insertEvent(42, SecurityEventType::PasskeyRegistered->value, '2026-09-03 12:00:02');
        $this->insertEvent(42, self::UNKNOWN_EVENT_TYPE, '2026-09-03 12:00:03');

        $firstPage = $this->repository->listForAccountAfter(42, 1);
        self::assertSame([SecurityEventType::PasskeyRegistered], $this->eventTypes($firstPage));

        $secondPage = $this->repository->listForAccountAfter(42, 1, $firstPage[0]);
        self::assertSame([SecurityEventType::LoginSuccess], $this->eventTypes($secondPage));

        self::assertSame([], $this->repository->listForAccountAfter(42, 1, $secondPage[0]));
    }

    public function testUnknownOnlyRowsReturnAnEmptyPageAndTerminate(): void
    {
        $this->insertEvent(42, self::UNKNOWN_EVENT_TYPE, '2026-09-03 12:00:00');
        $this->insertEvent(42, self::UNKNOWN_EVENT_TYPE, '2026-09-03 12:00:01');
        $this->insertEvent(42, self::UNKNOWN_EVENT_TYPE, '2026-09-03 12:00:02');

        self::assertSame([], $this->repository->listForAccountAfter(42, 2));
    }

    public function testEqualTimestampsPageByDescendingId(): void
    {
        $this->insertEvent(42, SecurityEventType::LoginSuccess->value, '2026-09-03 12:00:00');
        $this->insertEvent(42, SecurityEventType::Logout->value, '2026-09-03 12:00:00');
        $this->insertEvent(42, SecurityEventType::SessionRevoked->value, '2026-09-03 12:00:00');

        $firstPage = $this->repository->listForAccountAfter(42, 2);
        self::assertSame(
            [SecurityEventType::SessionRevoked, SecurityEventType::Logout],
            $this->eventTypes($firstPage),
        );

        $secondPage = $this->repository->listForAccountAfter(42, 2, $firstPage[1]);
        self::assertSame([SecurityEventType::LoginSuccess], $this->eventTypes($secondPage));
    }

    private function insertEvent(int $accountId, string $eventType, string $createdAt): int
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO security_events'
            . ' (account_id, canonical_username, event_type, auth_method, ip_address, user_agent, created_at)'
            . ' VALUES (?, NULL, ?, NULL, NULL, NULL, ?)',
        );
        $statement->bindValue(1, $accountId, PDO::PARAM_INT);
        $statement->bindValue(2, $eventType, PDO::PARAM_STR);
        $statement->bindValue(3, $createdAt, PDO::PARAM_STR);
        $statement->execute();

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param list<SecurityEventRecord> $records
     * @return list<SecurityEventType>
     */
    private function eventTypes(array $records): array
    {
        return array_map(
            static fn (SecurityEventRecord $record): SecurityEventType => $record->eventType,
            $records,
        );
    }
}
