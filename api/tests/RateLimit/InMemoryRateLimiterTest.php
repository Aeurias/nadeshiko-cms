<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\RateLimit;

use App\RateLimit\InMemoryRateLimiter;
use App\RateLimit\ProgressiveDelayPolicy;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class InMemoryRateLimiterTest extends TestCase
{
    private DateTimeImmutable $now;

    private InMemoryRateLimiter $limiter;

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-12-15T12:00:00+00:00');
        $clock = function (): DateTimeImmutable {
            return $this->now;
        };
        $this->limiter = new InMemoryRateLimiter(new ProgressiveDelayPolicy($clock));
    }

    public function testCheckOnUnknownBucketAllowsWithNoAttempts(): void
    {
        $decision = $this->limiter->check('login_ip', '203.0.113.10');

        self::assertTrue($decision->allowed);
        self::assertSame(0, $decision->retryAfterSeconds);
        self::assertSame(0, $decision->attempts);
    }

    public function testFailuresIncrementAndDelayProgressively(): void
    {
        $first = $this->limiter->recordFailure('login_ip', '203.0.113.10');
        self::assertTrue($first->allowed);
        self::assertSame(1, $first->attempts);
        self::assertSame(0, $first->retryAfterSeconds);

        for ($attempt = 2; $attempt <= 9; $attempt++) {
            $decision = $this->limiter->recordFailure('login_ip', '203.0.113.10');
            self::assertTrue($decision->allowed, 'Attempt ' . $attempt . ' should be free.');
            self::assertSame($attempt, $decision->attempts);
            self::assertSame(0, $decision->retryAfterSeconds);
        }

        $tenth = $this->limiter->recordFailure('login_ip', '203.0.113.10');
        self::assertFalse($tenth->allowed);
        self::assertSame(10, $tenth->attempts);
        self::assertSame(2, $tenth->retryAfterSeconds);

        $this->limiter->recordFailure('login_ip', '203.0.113.10');
        $twelfth = $this->limiter->recordFailure('login_ip', '203.0.113.10');
        self::assertFalse($twelfth->allowed);
        self::assertSame(12, $twelfth->attempts);
        self::assertSame(15, $twelfth->retryAfterSeconds);

        $this->limiter->recordFailure('login_ip', '203.0.113.10');
        $fourteenth = $this->limiter->recordFailure('login_ip', '203.0.113.10');
        self::assertFalse($fourteenth->allowed);
        self::assertSame(14, $fourteenth->attempts);
        self::assertSame(60, $fourteenth->retryAfterSeconds);
    }

    public function testGenericScopesKeepTheShorterDelayTable(): void
    {
        $first = $this->limiter->recordFailure('passkey_auth', '203.0.113.10');
        self::assertTrue($first->allowed);
        $this->limiter->recordFailure('passkey_auth', '203.0.113.10');
        $third = $this->limiter->recordFailure('passkey_auth', '203.0.113.10');
        self::assertFalse($third->allowed);
        self::assertSame(3, $third->attempts);
        self::assertSame(2, $third->retryAfterSeconds);
    }

    public function testCheckDoesNotIncrementTheCounter(): void
    {
        $this->recordLoginFailures(10);

        $checked = $this->limiter->check('login_ip', '203.0.113.10');
        self::assertFalse($checked->allowed);
        self::assertSame(10, $checked->attempts);
        self::assertSame(2, $checked->retryAfterSeconds);

        $checkedAgain = $this->limiter->check('login_ip', '203.0.113.10');
        self::assertSame(10, $checkedAgain->attempts);
    }

    public function testSuccessResetsTheBucket(): void
    {
        $this->limiter->recordFailure('login_account', 'someaccount');
        $this->limiter->recordFailure('login_account', 'someaccount');
        $this->limiter->recordFailure('login_account', 'someaccount');

        $this->limiter->recordSuccess('login_account', 'someaccount');

        $afterSuccess = $this->limiter->check('login_account', 'someaccount');
        self::assertTrue($afterSuccess->allowed);
        self::assertSame(0, $afterSuccess->attempts);

        $nextFailure = $this->limiter->recordFailure('login_account', 'someaccount');
        self::assertSame(1, $nextFailure->attempts);
    }

    public function testSuccessOnUnknownBucketIsHarmless(): void
    {
        $this->limiter->recordSuccess('login_ip', '203.0.113.99');

        $decision = $this->limiter->check('login_ip', '203.0.113.99');
        self::assertTrue($decision->allowed);
        self::assertSame(0, $decision->attempts);
    }

    public function testDifferentIdentifiersAreIsolated(): void
    {
        $this->recordLoginFailures(10);

        $other = $this->limiter->check('login_ip', '203.0.113.11');
        self::assertTrue($other->allowed);
        self::assertSame(0, $other->attempts);

        $otherFailure = $this->limiter->recordFailure('login_ip', '203.0.113.11');
        self::assertSame(1, $otherFailure->attempts);
    }

    public function testScopesAreIsolatedForTheSameIdentifier(): void
    {
        $this->recordLoginFailures(10);

        $accountScope = $this->limiter->check('login_account', '203.0.113.10');
        self::assertTrue($accountScope->allowed);
        self::assertSame(0, $accountScope->attempts);

        $this->limiter->recordSuccess('login_account', '203.0.113.10');
        $stillDelayed = $this->limiter->check('login_ip', '203.0.113.10');
        self::assertFalse($stillDelayed->allowed);
        self::assertSame(10, $stillDelayed->attempts);
    }

    public function testWindowExpiryResetsAttemptsExactlyAtTheBoundary(): void
    {
        $this->recordLoginFailures(10);

        $this->advanceSeconds(899);
        $justInside = $this->limiter->check('login_ip', '203.0.113.10');
        self::assertFalse($justInside->allowed);
        self::assertSame(10, $justInside->attempts);

        $this->advanceSeconds(1);
        $atBoundary = $this->limiter->check('login_ip', '203.0.113.10');
        self::assertTrue($atBoundary->allowed);
        self::assertSame(0, $atBoundary->attempts);
    }

    public function testFailureAfterExpiryStartsAFreshWindow(): void
    {
        $this->limiter->recordFailure('login_ip', '203.0.113.10');
        $this->advanceSeconds(900);

        $fresh = $this->limiter->recordFailure('login_ip', '203.0.113.10');
        self::assertTrue($fresh->allowed);
        self::assertSame(1, $fresh->attempts);

        // The new window is anchored at the post-expiry failure:
        // it is still live 899 s later and gone at 900 s.
        $this->advanceSeconds(899);
        self::assertSame(1, $this->limiter->check('login_ip', '203.0.113.10')->attempts);

        $this->advanceSeconds(1);
        self::assertSame(0, $this->limiter->check('login_ip', '203.0.113.10')->attempts);
    }

    public function testUnknownScopeAndEmptyIdentifierAreRejected(): void
    {
        try {
            $this->limiter->check('no_such_scope', '203.0.113.10');
            self::fail('Expected InvalidArgumentException for an unknown scope on check.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            $this->limiter->recordFailure('no_such_scope', '203.0.113.10');
            self::fail('Expected InvalidArgumentException for an unknown scope on recordFailure.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            $this->limiter->recordSuccess('no_such_scope', '203.0.113.10');
            self::fail('Expected InvalidArgumentException for an unknown scope on recordSuccess.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        $this->limiter->check('login_ip', '');
    }

    public function testPurgeExpiredDeletesOnlyExpiredBuckets(): void
    {
        $this->limiter->recordFailure('login_ip', '203.0.113.10');
        $this->limiter->recordFailure('register_ip', '203.0.113.10');

        // Nothing has expired at the window start instant.
        self::assertSame(0, $this->limiter->purgeExpired($this->now));

        // login_ip window is 900 s; register_ip window is 3600 s.
        $atLoginBoundary = $this->now->modify('+900 seconds');
        self::assertSame(1, $this->limiter->purgeExpired($atLoginBoundary));
        self::assertSame(0, $this->limiter->check('login_ip', '203.0.113.10')->attempts);
        self::assertSame(1, $this->limiter->check('register_ip', '203.0.113.10')->attempts);

        // A second purge at the same instant deletes nothing more.
        self::assertSame(0, $this->limiter->purgeExpired($atLoginBoundary));

        $atRegisterBoundary = $this->now->modify('+3600 seconds');
        self::assertSame(1, $this->limiter->purgeExpired($atRegisterBoundary));
        self::assertSame(0, $this->limiter->check('register_ip', '203.0.113.10')->attempts);
    }

    private function advanceSeconds(int $seconds): void
    {
        $this->now = $this->now->modify('+' . $seconds . ' seconds');
    }

    private function recordLoginFailures(int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->limiter->recordFailure('login_ip', '203.0.113.10');
        }
    }
}
