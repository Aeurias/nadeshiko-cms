<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth\OAuth;

use App\RateLimit\RateLimitScope;
use App\Tests\App\Support\FakeRateLimiter;
use Slim\Psr7\Factory\ServerRequestFactory;

final class OAuthRateLimitTest extends OAuthHandlerTestCase
{
    public function testStartChecksButDoesNotConsumeTheOAuthBucket(): void
    {
        $limiter = new FakeRateLimiter();
        $this->buildScenario(rateLimiter: $limiter);

        $response = $this->app->handle(
            (new ServerRequestFactory())->createServerRequest(
                'GET',
                '/auth/oauth/google',
                ['REMOTE_ADDR' => '127.0.0.1'],
            ),
        );

        self::assertSame(303, $response->getStatusCode());
        self::assertSame(
            [['scope' => RateLimitScope::OauthIp->value, 'identifier' => '127.0.0.1']],
            $limiter->checks,
        );
        self::assertSame([], $limiter->failures);
    }

    public function testSuccessfulCallbackClearsTheOAuthBucket(): void
    {
        $limiter = new FakeRateLimiter();
        $this->buildScenario(rateLimiter: $limiter);
        $this->identities->linkAccount('google', 'sub-123', 42, 'user@example.com');

        $response = $this->callbackRequestWithValidState('google', 'code-abc');

        self::assertSame(303, $response->getStatusCode());
        self::assertSame(
            [['scope' => RateLimitScope::OauthIp->value, 'identifier' => '127.0.0.1']],
            $limiter->successes,
        );
        self::assertSame([], $limiter->failures);
    }

    public function testFailedCallbackRecordsOneOAuthFailure(): void
    {
        $limiter = new FakeRateLimiter();
        $this->buildScenario(rateLimiter: $limiter);

        $response = $this->callbackRequestWithValidState('google', 'code-abc');

        $this->assertGenericFailure($response);
        self::assertSame(
            [['scope' => RateLimitScope::OauthIp->value, 'identifier' => '127.0.0.1']],
            $limiter->failures,
        );
        self::assertSame([], $limiter->successes);
    }

    public function testBlockedStartReturns429WithRetryAfter(): void
    {
        $limiter = new FakeRateLimiter();
        $limiter->blockedRetryAfter[RateLimitScope::OauthIp->value] = 12;
        $this->buildScenario(rateLimiter: $limiter);

        $response = $this->app->handle(
            (new ServerRequestFactory())->createServerRequest(
                'GET',
                '/auth/oauth/google',
                ['REMOTE_ADDR' => '127.0.0.1'],
            ),
        );

        self::assertSame(429, $response->getStatusCode());
        self::assertSame('12', $response->getHeaderLine('Retry-After'));
        self::assertStringContainsString('"error":"rate_limited"', (string) $response->getBody());
        self::assertSame([], $limiter->failures);
    }
}
