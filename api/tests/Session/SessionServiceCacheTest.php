<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Session;

use App\Session\SessionRecord;
use App\Session\SessionRepositoryInterface;
use App\Session\SessionService;
use App\Tests\Auth\InMemorySessionRepository;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class SessionServiceCacheTest extends TestCase
{
    private DateTimeImmutable $now;

    private CountingSessionRepository $repository;

    private SessionService $service;

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-12-16T12:00:00+00:00');
        $this->repository = new CountingSessionRepository();
        $clock = function (): DateTimeImmutable {
            return $this->now;
        };
        $this->service = new SessionService($this->repository, $clock);
    }

    public function testFindThenTouchReadsTheRowOnce(): void
    {
        $created = $this->service->create(42, 'password');

        self::assertNotNull($this->service->find($created->rawToken));
        self::assertNotNull($this->service->touch($created->rawToken));

        self::assertSame(1, $this->repository->findCalls);
    }

    public function testRepeatedFindReadsTheRowOnce(): void
    {
        $created = $this->service->create(42, 'password');

        self::assertNotNull($this->service->find($created->rawToken));
        self::assertNotNull($this->service->find($created->rawToken));

        self::assertSame(1, $this->repository->findCalls);
    }

    public function testTouchInvalidatesTheCachedRow(): void
    {
        $created = $this->service->create(42, 'password');
        $originalIdleExpiresAt = $created->record->idleExpiresAt;

        self::assertNotNull($this->service->find($created->rawToken));
        $this->advanceSeconds(600);
        self::assertNotNull($this->service->touch($created->rawToken));
        $reloaded = $this->service->find($created->rawToken);

        self::assertSame(2, $this->repository->findCalls);
        self::assertNotNull($reloaded);
        self::assertGreaterThan(
            $originalIdleExpiresAt->getTimestamp(),
            $reloaded->idleExpiresAt->getTimestamp(),
        );
    }

    public function testDestroyInvalidatesTheCachedRow(): void
    {
        $created = $this->service->create(42, 'password');

        self::assertNotNull($this->service->find($created->rawToken));
        $this->service->destroy($created->rawToken);

        self::assertNull($this->service->find($created->rawToken));
        self::assertSame(2, $this->repository->findCalls);
    }

    private function advanceSeconds(int $seconds): void
    {
        $this->now = $this->now->modify('+' . $seconds . ' seconds');
    }
}

final class CountingSessionRepository implements SessionRepositoryInterface
{
    public int $findCalls = 0;

    private readonly InMemorySessionRepository $records;

    public function __construct()
    {
        $this->records = new InMemorySessionRepository();
    }

    public function create(SessionRecord $record): void
    {
        $this->records->create($record);
    }

    public function replaceSession(SessionRecord $newRecord, string $oldTokenHash): void
    {
        $this->records->replaceSession($newRecord, $oldTokenHash);
    }

    public function findByTokenHash(string $tokenHash): ?SessionRecord
    {
        $this->findCalls++;

        return $this->records->findByTokenHash($tokenHash);
    }

    /**
     * @return list<SessionRecord>
     */
    public function listForAccount(int $accountId, int $limit = 20): array
    {
        return $this->records->listForAccount($accountId, $limit);
    }

    public function update(SessionRecord $record): void
    {
        $this->records->update($record);
    }

    public function setClaimRestricted(string $tokenHash, bool $restricted): void
    {
        $this->records->setClaimRestricted($tokenHash, $restricted);
    }

    public function touchSession(string $tokenHash, DateTimeImmutable $idleExpiresAt, DateTimeImmutable $now): bool
    {
        return $this->records->touchSession($tokenHash, $idleExpiresAt, $now);
    }

    public function deleteByTokenHash(string $tokenHash): void
    {
        $this->records->deleteByTokenHash($tokenHash);
    }

    public function deleteAllForAccount(int $accountId, ?string $exceptTokenHash): void
    {
        $this->records->deleteAllForAccount($accountId, $exceptTokenHash);
    }

    public function deleteOthersForAccount(int $accountId, string $exceptTokenHash): void
    {
        $this->records->deleteOthersForAccount($accountId, $exceptTokenHash);
    }

    public function deleteExpired(DateTimeImmutable $now): int
    {
        return $this->records->deleteExpired($now);
    }
}
