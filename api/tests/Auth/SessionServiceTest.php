<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth;

use App\Auth\TokenService;
use App\Session\SessionRecord;
use App\Session\SessionService;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SessionServiceTest extends TestCase
{
    private DateTimeImmutable $now;

    private InMemorySessionRepository $repository;

    private SessionService $service;

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-12-15T12:00:00+00:00');
        $this->repository = new InMemorySessionRepository();
        $clock = function (): DateTimeImmutable {
            return $this->now;
        };
        $this->service = new SessionService($this->repository, $clock);
    }

    public function testCreateStoresOnlyTokenAndCsrfHashes(): void
    {
        $created = $this->service->create(42, 'password');

        self::assertSame(43, strlen($created->rawToken));
        self::assertSame(hash('sha256', $created->rawToken), $created->record->tokenHash);
        self::assertSame(hash('sha256', $created->rawCsrfToken), $created->record->csrfTokenHash);
        self::assertSame(42, $created->record->accountId);
        self::assertSame('password', $created->record->authMethod);
        self::assertSame($created->record, $this->repository->findByTokenHash($created->record->tokenHash));
    }

    public function testCreateSetsIdleAndAbsoluteExpiries(): void
    {
        $created = $this->service->create(42, 'password');

        self::assertSame(
            SessionService::IDLE_TIMEOUT_SECONDS,
            $created->record->idleExpiresAt->getTimestamp() - $created->record->createdAt->getTimestamp(),
        );
        self::assertSame(
            SessionService::ABSOLUTE_TIMEOUT_SECONDS,
            $created->record->absoluteExpiresAt->getTimestamp() - $created->record->createdAt->getTimestamp(),
        );
    }

    public function testRememberMeExtendsAbsoluteExpiryToThirtyDays(): void
    {
        $created = $this->service->create(42, 'password', true);

        self::assertSame(
            SessionService::REMEMBER_TIMEOUT_SECONDS,
            $created->record->absoluteExpiresAt->getTimestamp() - $created->record->createdAt->getTimestamp(),
        );
        self::assertSame(
            SessionService::IDLE_TIMEOUT_SECONDS,
            $created->record->idleExpiresAt->getTimestamp() - $created->record->createdAt->getTimestamp(),
        );
    }

    public function testCreateRejectsInvalidAccountOrAuthMethod(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service->create(0, 'password');
    }

    public function testFindReturnsLiveRecordAndNullForUnknownOrEmptyToken(): void
    {
        $created = $this->service->create(42, 'password');

        self::assertSame($created->record, $this->service->find($created->rawToken));
        self::assertNull($this->service->find('not-a-session-token'));
        self::assertNull($this->service->find(''));
    }

    public function testFindDeletesIdleExpiredSession(): void
    {
        $created = $this->service->create(42, 'password');
        $this->advanceSeconds(SessionService::IDLE_TIMEOUT_SECONDS);

        self::assertNull($this->service->find($created->rawToken));
        self::assertSame(0, $this->repository->count());
    }

    public function testFindDeletesAbsolutelyExpiredSessionEvenWhenTouched(): void
    {
        $created = $this->service->create(42, 'password', true);
        // Stay active just inside each idle window until the absolute end.
        $target = $created->record->absoluteExpiresAt->getTimestamp() - 10;
        while ($this->now->getTimestamp() < $target) {
            $step = min(
                SessionService::IDLE_TIMEOUT_SECONDS - 60,
                $target - $this->now->getTimestamp(),
            );
            $this->advanceSeconds($step);
            self::assertNotNull($this->service->touch($created->rawToken));
        }

        $touched = $this->service->touch($created->rawToken);
        self::assertNotNull($touched);
        self::assertSame($created->record->absoluteExpiresAt, $touched->idleExpiresAt);

        $this->advanceSeconds(
            $created->record->absoluteExpiresAt->getTimestamp() - $this->now->getTimestamp() + 1,
        );
        self::assertNull($this->service->find($created->rawToken));
        self::assertSame(0, $this->repository->count());
    }

    public function testTouchSlidesIdleExpiryWithinAbsoluteLimit(): void
    {
        $created = $this->service->create(42, 'password');
        $this->advanceSeconds(intdiv(SessionService::IDLE_TIMEOUT_SECONDS, 2));

        $touched = $this->service->touch($created->rawToken);

        self::assertNotNull($touched);
        self::assertSame($this->now->getTimestamp(), $touched->lastActivityAt->getTimestamp());
        self::assertSame(
            $this->now->getTimestamp() + SessionService::IDLE_TIMEOUT_SECONDS,
            $touched->idleExpiresAt->getTimestamp(),
        );
        self::assertSame(
            $created->record->absoluteExpiresAt,
            $touched->absoluteExpiresAt,
        );
    }

    public function testRegenerateRotatesTokenAndCsrfPreservingAbsoluteExpiry(): void
    {
        $created = $this->service->create(42, 'password');
        $this->advanceSeconds(600);

        $regenerated = $this->service->regenerate($created->rawToken);

        self::assertNotNull($regenerated);
        self::assertNotSame($created->rawToken, $regenerated->rawToken);
        self::assertNotSame($created->rawCsrfToken, $regenerated->rawCsrfToken);
        self::assertSame($created->record->createdAt, $regenerated->record->createdAt);
        self::assertSame($created->record->absoluteExpiresAt, $regenerated->record->absoluteExpiresAt);
        self::assertNull($this->service->find($created->rawToken));
        self::assertSame($regenerated->record, $this->service->find($regenerated->rawToken));
        self::assertSame(1, $this->repository->count());
    }

    public function testRegenerateUnknownTokenReturnsNull(): void
    {
        self::assertNull($this->service->regenerate('not-a-session-token'));
    }

    public function testRotateCsrfTokenStoresNewHash(): void
    {
        $created = $this->service->create(42, 'password');

        $rawCsrf = $this->service->rotateCsrfToken($created->rawToken);

        self::assertNotNull($rawCsrf);
        self::assertNotSame($created->rawCsrfToken, $rawCsrf);
        $stored = $this->repository->findByTokenHash($created->record->tokenHash);
        self::assertNotNull($stored);
        self::assertSame(hash('sha256', $rawCsrf), $stored->csrfTokenHash);
    }

    public function testMarkStepUpRecordsTimestamp(): void
    {
        $created = $this->service->create(42, 'password');
        $this->advanceSeconds(120);

        $updated = $this->service->markStepUp($created->rawToken);

        self::assertNotNull($updated);
        self::assertNotNull($updated->stepUpAt);
        self::assertSame($this->now->getTimestamp(), $updated->stepUpAt->getTimestamp());
    }

    public function testDestroyRemovesSessionAndToleratesEmptyToken(): void
    {
        $created = $this->service->create(42, 'password');
        $this->service->destroy('');
        $this->service->destroy($created->rawToken);

        self::assertNull($this->service->find($created->rawToken));
        self::assertSame(0, $this->repository->count());
    }

    public function testDestroyAllForAccountKeepsExceptedSession(): void
    {
        $current = $this->service->create(42, 'password');
        $other = $this->service->create(42, 'password');
        $neighbour = $this->service->create(7, 'password');

        $this->service->destroyAllForAccount(42, $current->rawToken);

        self::assertNotNull($this->service->find($current->rawToken));
        self::assertNull($this->service->find($other->rawToken));
        self::assertNotNull($this->service->find($neighbour->rawToken));
    }

    public function testCookieParametersMatchHostOnlySpec(): void
    {
        $created = $this->service->create(42, 'password');

        $parameters = $this->service->cookieParametersFor($created->rawToken, $created->record);

        self::assertSame([
            'name' => '__Host-wow-session',
            'value' => $created->rawToken,
            'expires' => $created->record->absoluteExpiresAt->getTimestamp(),
            'path' => '/',
            'domain' => null,
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ], $parameters);
    }

    public function testExpiredCookieParametersClearTheValue(): void
    {
        $parameters = $this->service->expiredCookieParameters();

        self::assertSame([
            'name' => '__Host-wow-session',
            'value' => '',
            'expires' => 1,
            'path' => '/',
            'domain' => null,
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ], $parameters);
    }

    public function testServiceSharesInjectedTokenServiceHashing(): void
    {
        $tokens = new TokenService(fn (): DateTimeImmutable => $this->now);
        $service = new SessionService(
            $this->repository,
            fn (): DateTimeImmutable => $this->now,
            $tokens,
        );
        $created = $service->create(42, 'password');

        self::assertTrue($tokens->matches($created->rawToken, $created->record->tokenHash));
    }

    public function testSessionRecordRejectsMalformedHashAccountAndMethod(): void
    {
        $tokenHash = str_repeat('a', 64);

        try {
            new SessionRecord(
                'not-hex',
                42,
                'password',
                null,
                $this->now,
                $this->now,
                $this->now,
                $this->now,
            );
            self::fail('Expected InvalidArgumentException for malformed token hash.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            new SessionRecord(
                $tokenHash,
                0,
                'password',
                null,
                $this->now,
                $this->now,
                $this->now,
                $this->now,
            );
            self::fail('Expected InvalidArgumentException for account id 0.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            new SessionRecord(
                $tokenHash,
                42,
                '',
                null,
                $this->now,
                $this->now,
                $this->now,
                $this->now,
            );
            self::fail('Expected InvalidArgumentException for empty auth method.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
    }

    private function advanceSeconds(int $seconds): void
    {
        $this->now = $this->now->modify('+' . $seconds . ' seconds');
    }
}
