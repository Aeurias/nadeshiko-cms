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

final class LoginSecurityEventsTest extends HandlerTestCase
{
    public function testLoginSuccessRecordsEventAndSetsSessionCsrfCookie(): void
    {
        $events = new FakeSecurityEventRepository();
        $app = $this->makeApp(securityEvents: $events);
        $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');

        $response = $this->post($app, '/auth/login', [
            'username' => 'PlayerOne',
            'password' => 'correct-horse',
            'cf-turnstile-response' => 'widget-token',
        ], remoteAddr: '203.0.113.9', userAgent: 'TestBrowser/1.0');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([
            [
                'accountId' => 42,
                'canonicalUsername' => 'PLAYERONE',
                'eventType' => SecurityEventType::LoginSuccess,
                'authMethod' => 'password',
                'ipAddress' => '203.0.113.9',
                'userAgent' => 'TestBrowser/1.0',
            ],
        ], $events->records);

        $payload = json_decode((string) $response->getBody(), true);
        self::assertIsArray($payload);
        $csrfToken = $payload['csrf_token'] ?? null;
        self::assertIsString($csrfToken);

        $sessionCsrfCookie = '';
        foreach ($response->getHeader('Set-Cookie') as $cookieLine) {
            if (str_starts_with($cookieLine, CsrfService::SESSION_CSRF_COOKIE_NAME . '=')) {
                $sessionCsrfCookie = $cookieLine;
            }
        }

        self::assertStringContainsString(
            CsrfService::SESSION_CSRF_COOKIE_NAME . '=' . $csrfToken . ';',
            $sessionCsrfCookie,
        );
        self::assertStringContainsString('Path=/', $sessionCsrfCookie);
        self::assertStringContainsString('Secure', $sessionCsrfCookie);
        self::assertStringContainsString('HttpOnly', $sessionCsrfCookie);
        self::assertStringContainsString('SameSite=Lax', $sessionCsrfCookie);
        self::assertStringNotContainsString('Domain=', $sessionCsrfCookie);
    }

    public function testLoginFailureRecordsEventForKnownAndUnknownUsers(): void
    {
        $events = new FakeSecurityEventRepository();
        $app = $this->makeApp(securityEvents: $events);
        $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');

        $known = $this->post($app, '/auth/login', [
            'username' => 'PlayerOne',
            'password' => 'wrong-password',
            'cf-turnstile-response' => 'widget-token',
        ], remoteAddr: '203.0.113.9', userAgent: 'TestBrowser/1.0');
        self::assertSame(401, $known->getStatusCode());

        $unknown = $this->post($app, '/auth/login', [
            'username' => 'Ghost',
            'password' => 'whatever1',
            'cf-turnstile-response' => 'widget-token',
        ], remoteAddr: '203.0.113.10', userAgent: 'TestBrowser/2.0');
        self::assertSame(401, $unknown->getStatusCode());

        self::assertSame([
            [
                'accountId' => 42,
                'canonicalUsername' => 'PLAYERONE',
                'eventType' => SecurityEventType::LoginFailure,
                'authMethod' => 'password',
                'ipAddress' => '203.0.113.9',
                'userAgent' => 'TestBrowser/1.0',
            ],
            [
                'accountId' => null,
                'canonicalUsername' => 'GHOST',
                'eventType' => SecurityEventType::LoginFailure,
                'authMethod' => 'password',
                'ipAddress' => '203.0.113.10',
                'userAgent' => 'TestBrowser/2.0',
            ],
        ], $events->records);
    }

    public function testRateLimitedLoginRecordsNoSecurityEvent(): void
    {
        $limiter = new FakeRateLimiter();
        $limiter->blockedRetryAfter[RateLimitScope::LoginIp->value] = 30;
        $events = new FakeSecurityEventRepository();
        $app = $this->makeApp(rateLimiter: $limiter, securityEvents: $events);
        $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');

        $response = $this->post($app, '/auth/login', [
            'username' => 'PlayerOne',
            'password' => 'correct-horse',
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertSame(429, $response->getStatusCode());
        self::assertSame([], $events->records);
    }

    public function testLoginSuccessStillSucceedsWhenSecurityEventRecordingThrows(): void
    {
        $events = new FakeSecurityEventRepository();
        $events->throwsOnRecord = true;
        $app = $this->makeApp(securityEvents: $events);
        $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');

        $response = $this->post($app, '/auth/login', [
            'username' => 'PlayerOne',
            'password' => 'correct-horse',
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, $this->sessionRepository->count());
    }

    public function testLogoutRecordsEventAndClearsSessionCsrfCookie(): void
    {
        $events = new FakeSecurityEventRepository();
        $app = $this->makeApp(securityEvents: $events);
        $created = $this->sessionService->create(42, 'password');

        $response = $this->post(
            $app,
            '/auth/logout',
            ['_csrf' => $created->rawCsrfToken],
            [SessionService::COOKIE_NAME => $created->rawToken],
            false,
            remoteAddr: '198.51.100.5',
            userAgent: 'TestBrowser/1.0',
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertNull($this->sessionService->find($created->rawToken));
        self::assertSame([
            [
                'accountId' => 42,
                'canonicalUsername' => null,
                'eventType' => SecurityEventType::Logout,
                'authMethod' => 'password',
                'ipAddress' => '198.51.100.5',
                'userAgent' => 'TestBrowser/1.0',
            ],
        ], $events->records);

        $sessionCsrfCookie = '';
        foreach ($response->getHeader('Set-Cookie') as $cookieLine) {
            if (str_starts_with($cookieLine, CsrfService::SESSION_CSRF_COOKIE_NAME . '=')) {
                $sessionCsrfCookie = $cookieLine;
            }
        }

        self::assertStringContainsString(
            CsrfService::SESSION_CSRF_COOKIE_NAME . '=;',
            $sessionCsrfCookie,
        );
        self::assertStringContainsString('Expires=Thu, 01 Jan 1970 00:00:00 GMT', $sessionCsrfCookie);
        self::assertStringContainsString('Path=/', $sessionCsrfCookie);
        self::assertStringContainsString('Secure', $sessionCsrfCookie);
        self::assertStringContainsString('HttpOnly', $sessionCsrfCookie);
        self::assertStringContainsString('SameSite=Lax', $sessionCsrfCookie);
        self::assertStringNotContainsString('Domain=', $sessionCsrfCookie);
    }
}
