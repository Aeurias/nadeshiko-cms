<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Session;

use App\App\Http\InMemorySessionRepository as HttpInMemorySessionRepository;
use App\Session\SessionRecord;
use App\Session\SessionService;
use App\Tests\Auth\InMemorySessionRepository;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class SessionClaimFlagTest extends TestCase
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

    public function testClaimFlagDefaultsFalseAndRoundTripsThroughFake(): void
    {
        $unrestricted = $this->record(str_repeat('a', 64), false);
        $restricted = $this->record(str_repeat('b', 64), true);

        self::assertFalse($unrestricted->claimRestricted);

        $this->repository->create($unrestricted);
        $this->repository->create($restricted);

        self::assertFalse($this->repository->findByTokenHash($unrestricted->tokenHash)?->claimRestricted);
        self::assertTrue($this->repository->findByTokenHash($restricted->tokenHash)?->claimRestricted);
    }

    public function testCopiersPreserveClaimFlag(): void
    {
        $restricted = $this->record(str_repeat('a', 64), true);
        $later = $this->now->modify('+600 seconds');

        self::assertTrue($restricted->withActivity($later, $later->modify('+3600 seconds'))->claimRestricted);
        self::assertTrue($restricted->withCsrfTokenHash(str_repeat('c', 64))->claimRestricted);
        self::assertTrue($restricted->withStepUpAt($later)->claimRestricted);
        self::assertFalse($restricted->withClaimRestricted(false)->claimRestricted);
        self::assertTrue($restricted->withClaimRestricted(false)->withClaimRestricted(true)->claimRestricted);
    }

    public function testCreatePassesClaimRestrictedThroughAndDefaultsFalse(): void
    {
        $default = $this->service->create(42, 'password');
        $restricted = $this->service->create(42, 'password', claimRestricted: true);

        self::assertFalse($default->record->claimRestricted);
        self::assertTrue($restricted->record->claimRestricted);
        self::assertTrue($this->repository->findByTokenHash($restricted->record->tokenHash)?->claimRestricted);
    }

    public function testClearClaimRestrictionClearsFlagWithoutSlidingExpiry(): void
    {
        $created = $this->service->create(42, 'password', claimRestricted: true);
        $this->advanceSeconds(600);

        $cleared = $this->service->clearClaimRestriction($created->record->tokenHash);

        self::assertNotNull($cleared);
        self::assertSame($created->record->tokenHash, $cleared->tokenHash);
        self::assertFalse($cleared->claimRestricted);
        self::assertSame(
            $created->record->idleExpiresAt->getTimestamp(),
            $cleared->idleExpiresAt->getTimestamp(),
            'Clearing the flag must not slide the idle expiry.',
        );
        self::assertSame(
            $created->record->absoluteExpiresAt->getTimestamp(),
            $cleared->absoluteExpiresAt->getTimestamp(),
        );
        self::assertSame(
            $created->record->lastActivityAt->getTimestamp(),
            $cleared->lastActivityAt->getTimestamp(),
            'Clearing the flag must not count as activity.',
        );

        $stored = $this->repository->findByTokenHash($created->record->tokenHash);
        self::assertNotNull($stored);
        self::assertFalse($stored->claimRestricted);
    }

    public function testClearClaimRestrictionReturnsNullForUnknownHash(): void
    {
        self::assertNull($this->service->clearClaimRestriction(str_repeat('f', 64)));
    }

    public function testSetClaimRestrictedOnUnknownHashIsNoOp(): void
    {
        $this->repository->setClaimRestricted(str_repeat('f', 64), true);

        self::assertSame(0, $this->repository->count());
    }

    public function testTouchSessionSlidesLiveSessionAndPreservesClaimFlagAndCsrf(): void
    {
        $record = $this->record(str_repeat('a', 64), true);
        $this->repository->create($record);

        $touchNow = $this->now->modify('+600 seconds');
        $newIdle = $touchNow->modify('+3600 seconds');

        self::assertTrue($this->repository->touchSession($record->tokenHash, $newIdle, $touchNow));

        $stored = $this->repository->findByTokenHash($record->tokenHash);
        self::assertNotNull($stored);
        self::assertSame($newIdle->getTimestamp(), $stored->idleExpiresAt->getTimestamp());
        self::assertSame($touchNow->getTimestamp(), $stored->lastActivityAt->getTimestamp());
        self::assertTrue($stored->claimRestricted, 'Touch must preserve the claim flag.');
        self::assertSame($record->csrfTokenHash, $stored->csrfTokenHash, 'Touch must preserve the CSRF hash.');
        self::assertSame(
            $record->absoluteExpiresAt->getTimestamp(),
            $stored->absoluteExpiresAt->getTimestamp(),
        );
    }

    public function testTouchSessionReturnsFalseForRevokedAndExpiredSessions(): void
    {
        $idleExpired = new SessionRecord(
            tokenHash: str_repeat('b', 64),
            accountId: 42,
            authMethod: 'password',
            csrfTokenHash: null,
            createdAt: $this->now->modify('-7200 seconds'),
            lastActivityAt: $this->now->modify('-7200 seconds'),
            idleExpiresAt: $this->now,
            absoluteExpiresAt: $this->now->modify('+7200 seconds'),
            claimRestricted: true,
        );
        $absoluteExpired = new SessionRecord(
            tokenHash: str_repeat('c', 64),
            accountId: 42,
            authMethod: 'password',
            csrfTokenHash: null,
            createdAt: $this->now->modify('-7200 seconds'),
            lastActivityAt: $this->now->modify('-3600 seconds'),
            idleExpiresAt: $this->now->modify('+7200 seconds'),
            absoluteExpiresAt: $this->now,
            claimRestricted: true,
        );
        $this->repository->create($idleExpired);
        $this->repository->create($absoluteExpired);

        $newIdle = $this->now->modify('+3600 seconds');

        self::assertFalse(
            $this->repository->touchSession(str_repeat('f', 64), $newIdle, $this->now),
            'An unknown (revoked) token hash must not touch.',
        );
        self::assertFalse($this->repository->touchSession($idleExpired->tokenHash, $newIdle, $this->now));
        self::assertFalse($this->repository->touchSession($absoluteExpired->tokenHash, $newIdle, $this->now));

        self::assertSame($idleExpired, $this->repository->findByTokenHash($idleExpired->tokenHash));
        self::assertSame($absoluteExpired, $this->repository->findByTokenHash($absoluteExpired->tokenHash));
    }

    public function testServiceTouchPreservesClaimFlagAndCsrfAndSlidesIdleExpiry(): void
    {
        $created = $this->service->create(42, 'password', claimRestricted: true);
        $this->advanceSeconds(intdiv(SessionService::IDLE_TIMEOUT_SECONDS, 2));

        $touched = $this->service->touch($created->rawToken);

        self::assertNotNull($touched);
        self::assertTrue($touched->claimRestricted);
        self::assertSame($created->record->csrfTokenHash, $touched->csrfTokenHash);
        self::assertSame($this->now->getTimestamp(), $touched->lastActivityAt->getTimestamp());
        self::assertSame(
            $this->now->getTimestamp() + SessionService::IDLE_TIMEOUT_SECONDS,
            $touched->idleExpiresAt->getTimestamp(),
        );

        $stored = $this->repository->findByTokenHash($created->record->tokenHash);
        self::assertNotNull($stored);
        self::assertTrue($stored->claimRestricted);
        self::assertSame($touched->idleExpiresAt->getTimestamp(), $stored->idleExpiresAt->getTimestamp());
    }

    public function testServiceTouchCapsIdleExpiryAtAbsoluteLimit(): void
    {
        $rawToken = 'claim-cap-raw-token';
        $record = new SessionRecord(
            tokenHash: hash('sha256', $rawToken),
            accountId: 42,
            authMethod: 'password',
            csrfTokenHash: str_repeat('c', 64),
            createdAt: $this->now,
            lastActivityAt: $this->now,
            idleExpiresAt: $this->now->modify('+600 seconds'),
            absoluteExpiresAt: $this->now->modify('+900 seconds'),
            claimRestricted: true,
        );
        $this->repository->create($record);

        $touched = $this->service->touch($rawToken);

        self::assertNotNull($touched);
        self::assertSame(
            $record->absoluteExpiresAt->getTimestamp(),
            $touched->idleExpiresAt->getTimestamp(),
            'Touch must cap the slid idle expiry at the absolute expiry.',
        );
        self::assertTrue($touched->claimRestricted);
        self::assertSame($record->csrfTokenHash, $touched->csrfTokenHash);
    }

    public function testServiceTouchReturnsNullForExpiredAndRevokedSessions(): void
    {
        $expired = $this->service->create(42, 'password');
        $this->advanceSeconds(SessionService::IDLE_TIMEOUT_SECONDS);
        self::assertNull($this->service->touch($expired->rawToken));

        $revoked = $this->service->create(42, 'password');
        $this->service->destroy($revoked->rawToken);
        self::assertNull($this->service->touch($revoked->rawToken));
    }

    public function testRegeneratePreservesClaimFlag(): void
    {
        $restricted = $this->service->create(42, 'password', claimRestricted: true);
        $unrestricted = $this->service->create(42, 'password');
        $this->advanceSeconds(600);

        $regeneratedRestricted = $this->service->regenerate($restricted->rawToken);
        $regeneratedUnrestricted = $this->service->regenerate($unrestricted->rawToken);

        self::assertNotNull($regeneratedRestricted);
        self::assertTrue($regeneratedRestricted->record->claimRestricted);
        self::assertTrue(
            $this->repository->findByTokenHash($regeneratedRestricted->record->tokenHash)?->claimRestricted,
        );
        self::assertNotNull($regeneratedUnrestricted);
        self::assertFalse($regeneratedUnrestricted->record->claimRestricted);
    }

    public function testDeleteExpiredCountsEachExpiryKindOnce(): void
    {
        $live = $this->record(str_repeat('a', 64), true);
        $idleOnly = new SessionRecord(
            tokenHash: str_repeat('b', 64),
            accountId: 42,
            authMethod: 'password',
            csrfTokenHash: null,
            createdAt: $this->now->modify('-7200 seconds'),
            lastActivityAt: $this->now->modify('-7200 seconds'),
            idleExpiresAt: $this->now->modify('-10 seconds'),
            absoluteExpiresAt: $this->now->modify('+7200 seconds'),
        );
        $absoluteOnly = new SessionRecord(
            tokenHash: str_repeat('c', 64),
            accountId: 42,
            authMethod: 'password',
            csrfTokenHash: null,
            createdAt: $this->now->modify('-7200 seconds'),
            lastActivityAt: $this->now->modify('-3600 seconds'),
            idleExpiresAt: $this->now->modify('+7200 seconds'),
            absoluteExpiresAt: $this->now->modify('-10 seconds'),
        );
        $bothExpired = new SessionRecord(
            tokenHash: str_repeat('d', 64),
            accountId: 42,
            authMethod: 'password',
            csrfTokenHash: null,
            createdAt: $this->now->modify('-7200 seconds'),
            lastActivityAt: $this->now->modify('-7200 seconds'),
            idleExpiresAt: $this->now->modify('-10 seconds'),
            absoluteExpiresAt: $this->now->modify('-10 seconds'),
        );

        foreach ([$live, $idleOnly, $absoluteOnly, $bothExpired] as $record) {
            $this->repository->create($record);
        }

        // The fake sweeps in one pass; a row expired on both
        // grounds is still one deleted session.
        self::assertSame(3, $this->repository->deleteExpired($this->now));
        self::assertNotNull($this->repository->findByTokenHash($live->tokenHash));
        self::assertNull($this->repository->findByTokenHash($idleOnly->tokenHash));
        self::assertNull($this->repository->findByTokenHash($absoluteOnly->tokenHash));
        self::assertNull($this->repository->findByTokenHash($bothExpired->tokenHash));
        self::assertSame(0, $this->repository->deleteExpired($this->now));
    }

    public function testHttpInMemoryRepositoryImplementsClaimFlagAndTouch(): void
    {
        $repository = new HttpInMemorySessionRepository();
        $record = $this->record(str_repeat('e', 64), true);
        $repository->create($record);

        $repository->setClaimRestricted($record->tokenHash, false);
        self::assertFalse($repository->findByTokenHash($record->tokenHash)?->claimRestricted);

        $repository->setClaimRestricted(str_repeat('f', 64), true);
        self::assertNull($repository->findByTokenHash(str_repeat('f', 64)));

        $touchNow = $this->now->modify('+600 seconds');
        $newIdle = $touchNow->modify('+3600 seconds');
        self::assertTrue($repository->touchSession($record->tokenHash, $newIdle, $touchNow));
        self::assertSame(
            $newIdle->getTimestamp(),
            $repository->findByTokenHash($record->tokenHash)?->idleExpiresAt->getTimestamp(),
        );
        self::assertFalse($repository->touchSession(str_repeat('f', 64), $newIdle, $touchNow));
        self::assertFalse(
            $repository->touchSession($record->tokenHash, $newIdle, $newIdle),
            'A session at its idle expiry must not touch.',
        );
    }

    private function record(string $tokenHash, bool $claimRestricted): SessionRecord
    {
        return new SessionRecord(
            tokenHash: $tokenHash,
            accountId: 42,
            authMethod: 'password',
            csrfTokenHash: str_repeat('a', 64),
            createdAt: $this->now,
            lastActivityAt: $this->now,
            idleExpiresAt: $this->now->modify('+3600 seconds'),
            absoluteExpiresAt: $this->now->modify('+7200 seconds'),
            claimRestricted: $claimRestricted,
        );
    }

    private function advanceSeconds(int $seconds): void
    {
        $this->now = $this->now->modify('+' . $seconds . ' seconds');
    }
}
