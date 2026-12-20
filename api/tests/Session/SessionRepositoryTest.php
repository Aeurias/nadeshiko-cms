<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Session;

use App\Session\SessionRecord;
use App\Session\SessionService;
use App\Tests\Auth\InMemorySessionRepository;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class SessionRepositoryTest extends TestCase
{
    private DateTimeImmutable $now;

    private InMemorySessionRepository $repository;

    private SessionService $service;

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-12-16T12:00:00+00:00');
        $this->repository = new InMemorySessionRepository();
        $clock = function (): DateTimeImmutable {
            return $this->now;
        };
        $this->service = new SessionService($this->repository, $clock);
    }

    public function testRegenerateLeavesExactlyOneSession(): void
    {
        $created = $this->service->create(42, 'password');
        $this->advanceSeconds(600);

        $regenerated = $this->service->regenerate($created->rawToken);

        self::assertNotNull($regenerated);
        self::assertSame(1, $this->repository->count());
        self::assertNull($this->repository->findByTokenHash($created->record->tokenHash));
        self::assertSame($regenerated->record, $this->repository->findByTokenHash($regenerated->record->tokenHash));
        self::assertNull($this->service->find($created->rawToken));
        self::assertNotNull($this->service->find($regenerated->rawToken));
    }

    public function testReplaceSessionDeletesOldHashAndKeepsOnlyNewRecord(): void
    {
        $created = $this->service->create(42, 'password');
        $replacement = $this->record(
            str_repeat('e', 64),
            $created->record->idleExpiresAt,
            $created->record->absoluteExpiresAt,
        );

        $this->repository->replaceSession($replacement, $created->record->tokenHash);

        self::assertSame(1, $this->repository->count());
        self::assertNull($this->repository->findByTokenHash($created->record->tokenHash));
        self::assertSame($replacement, $this->repository->findByTokenHash($replacement->tokenHash));
    }

    public function testDeleteExpiredRemovesIdleAndAbsoluteSessionsAtBoundary(): void
    {
        $live = $this->record(
            str_repeat('a', 64),
            $this->now->modify('+3600 seconds'),
            $this->now->modify('+7200 seconds'),
        );
        $idleAtBoundary = $this->record(
            str_repeat('b', 64),
            $this->now,
            $this->now->modify('+7200 seconds'),
        );
        $absoluteAtBoundary = $this->record(
            str_repeat('c', 64),
            $this->now->modify('+7200 seconds'),
            $this->now,
        );
        $expiresInOneSecond = $this->record(
            str_repeat('d', 64),
            $this->now->modify('+1 second'),
            $this->now->modify('+7200 seconds'),
        );

        foreach ([$live, $idleAtBoundary, $absoluteAtBoundary, $expiresInOneSecond] as $record) {
            $this->repository->create($record);
        }

        self::assertSame(2, $this->repository->deleteExpired($this->now));
        self::assertSame(2, $this->repository->count());
        self::assertNotNull($this->repository->findByTokenHash($live->tokenHash));
        self::assertNotNull($this->repository->findByTokenHash($expiresInOneSecond->tokenHash));
        self::assertNull($this->repository->findByTokenHash($idleAtBoundary->tokenHash));
        self::assertNull($this->repository->findByTokenHash($absoluteAtBoundary->tokenHash));

        self::assertSame(0, $this->repository->deleteExpired($this->now));
        self::assertSame(1, $this->repository->deleteExpired($this->now->modify('+1 second')));
        self::assertSame(1, $this->repository->count());
        self::assertNotNull($this->repository->findByTokenHash($live->tokenHash));
    }

    public function testPurgeExpiredUsesServiceClockAtBoundary(): void
    {
        $stale = $this->service->create(42, 'password');
        $this->advanceSeconds(SessionService::IDLE_TIMEOUT_SECONDS);
        $fresh = $this->service->create(42, 'password');

        self::assertSame(1, $this->service->purgeExpired());
        self::assertNull($this->repository->findByTokenHash($stale->record->tokenHash));
        self::assertNotNull($this->repository->findByTokenHash($fresh->record->tokenHash));
        self::assertSame(1, $this->repository->count());
        self::assertSame(0, $this->service->purgeExpired());
    }

    private function record(
        string $tokenHash,
        DateTimeImmutable $idleExpiresAt,
        DateTimeImmutable $absoluteExpiresAt,
    ): SessionRecord {
        return new SessionRecord(
            tokenHash: $tokenHash,
            accountId: 42,
            authMethod: 'password',
            csrfTokenHash: null,
            createdAt: $this->now,
            lastActivityAt: $this->now,
            idleExpiresAt: $idleExpiresAt,
            absoluteExpiresAt: $absoluteExpiresAt,
        );
    }

    private function advanceSeconds(int $seconds): void
    {
        $this->now = $this->now->modify('+' . $seconds . ' seconds');
    }
}
