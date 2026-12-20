<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App\Auth;

use App\Auth\SecurityEventType;
use App\Auth\WebsiteBanRecord;
use App\Auth\WebsiteBanRepositoryInterface;
use DateTimeImmutable;
use App\RateLimit\RateLimitScope;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Tests\App\Support\FakeRateLimiter;
use App\Tests\App\Support\FakeSecurityEventRepository;
use App\Tests\App\Support\HandlerTestCase;
use Slim\App as SlimApplication;
use App\Tests\App\Support\FakeWebsiteBans;

final class LoginRateLimitHandlersTest extends HandlerTestCase
{
    public function testRateLimitedLoginReturns429WithoutCredentialLookup(): void
    {
        $limiter = new FakeRateLimiter();
        $limiter->blockedRetryAfter[RateLimitScope::LoginIp->value] = 30;
        $limiter->blockedRetryAfter[RateLimitScope::LoginAccount->value] = 12;
        $app = $this->makeApp(rateLimiter: $limiter);
        $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');

        $response = $this->post($app, '/auth/login', [
            'username' => 'PlayerOne',
            'password' => 'correct-horse',
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertSame(429, $response->getStatusCode());
        self::assertStringContainsString('"error":"rate_limited"', (string) $response->getBody());
        self::assertStringContainsString('"retry_after":30', (string) $response->getBody());
        self::assertSame(0, $this->accounts->findCalls);
        self::assertSame(0, $this->sessionRepository->count());
        self::assertSame([], $limiter->failures);
        self::assertSame([], $limiter->successes);
    }

    public function testLoginFailureRecordsFailureOnBothBucketsIncludingUnknownUser(): void
    {
        $limiter = new FakeRateLimiter();
        $app = $this->makeApp(rateLimiter: $limiter);

        $response = $this->post($app, '/auth/login', [
            'username' => 'Ghost',
            'password' => 'whatever1',
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame([
            ['scope' => 'login_ip', 'identifier' => '127.0.0.1'],
            ['scope' => 'login_account', 'identifier' => 'GHOST'],
        ], $limiter->failures);
    }

    public function testLoginSuccessRecordsSuccessOnlyOnAccountBucketAndCapturesIpAndUserAgent(): void
    {
        $limiter = new FakeRateLimiter();
        $app = $this->makeApp(rateLimiter: $limiter);
        $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');

        $response = $this->post($app, '/auth/login', [
            'username' => 'PlayerOne',
            'password' => 'correct-horse',
            'cf-turnstile-response' => 'widget-token',
        ], remoteAddr: '203.0.113.9', userAgent: 'TestBrowser/1.0');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([
            ['scope' => 'login_account', 'identifier' => 'PLAYERONE'],
        ], $limiter->successes);

        self::assertSame(1, preg_match('/__Host-wow-session=([^;]+);/', $response->getHeaderLine('Set-Cookie'), $matches));
        $record = $this->sessionService->find($matches[1]);
        self::assertNotNull($record);
        self::assertSame('203.0.113.9', $record->ipAddress);
        self::assertSame('TestBrowser/1.0', $record->userAgent);
    }

    public function testRateLimitEnabledZeroDisablesSuppliedLimiter(): void
    {
        $previous = getenv('RATE_LIMIT_ENABLED');
        putenv('RATE_LIMIT_ENABLED=0');

        try {
            $limiter = new FakeRateLimiter();
            $limiter->blockedRetryAfter[RateLimitScope::LoginIp->value] = 30;
            $app = $this->makeApp(rateLimiter: $limiter);
            $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');

            $response = $this->post($app, '/auth/login', [
                'username' => 'PlayerOne',
                'password' => 'correct-horse',
                'cf-turnstile-response' => 'widget-token',
            ]);

            self::assertSame(200, $response->getStatusCode());
            self::assertSame([], $limiter->checks);
        } finally {
            if ($previous === false) {
                putenv('RATE_LIMIT_ENABLED');
            } else {
                putenv('RATE_LIMIT_ENABLED=' . $previous);
            }
        }
    }

    public function testLoginWithEmptyClientIpUsesSharedUnknownBucket(): void
    {
        $limiter = new FakeRateLimiter();
        $limiter->blockedRetryAfter[RateLimitScope::LoginIp->value] = 30;
        $app = $this->makeApp(rateLimiter: $limiter);
        $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');

        $response = $this->post($app, '/auth/login', [
            'username' => 'PlayerOne',
            'password' => 'correct-horse',
            'cf-turnstile-response' => 'widget-token',
        ], remoteAddr: '');

        self::assertSame(429, $response->getStatusCode());
        self::assertContains(['scope' => 'login_ip', 'identifier' => 'unknown'], $limiter->checks);
        self::assertSame(0, $this->accounts->findCalls);
    }
}
