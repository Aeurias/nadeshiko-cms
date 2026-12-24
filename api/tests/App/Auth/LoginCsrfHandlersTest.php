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

final class LoginCsrfHandlersTest extends HandlerTestCase
{
    public function testMissingCsrfFailsBeforeTurnstileAndRepositories(): void
    {
        $app = $this->makeApp();
        $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');

        $response = $this->post($app, '/auth/login', [
            'username' => 'PlayerOne',
            'password' => 'correct-horse',
            'cf-turnstile-response' => 'widget-token',
        ], [], false);

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"csrf_failed"', (string) $response->getBody());
        self::assertSame(0, $this->turnstile->calls);
        self::assertSame(0, $this->accounts->findCalls);
        self::assertSame([], $this->tokenRepository->records);
        self::assertSame(0, $this->sessionRepository->count());
    }

    public function testWrongCsrfFailsBeforeTurnstileAndRepositories(): void
    {
        $app = $this->makeApp();
        $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');
        $csrf = $this->csrfService;
        $token = $csrf->issuePreAuthToken();

        $response = $this->post($app, '/auth/login', [
            'username' => 'PlayerOne',
            'password' => 'correct-horse',
            'cf-turnstile-response' => 'widget-token',
            '_csrf' => 'wrong-token',
        ], [CsrfService::COOKIE_NAME => $csrf->preAuthCookieValue($token)]);

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"csrf_failed"', (string) $response->getBody());
        self::assertSame(0, $this->turnstile->calls);
        self::assertSame(0, $this->accounts->findCalls);
        self::assertSame(0, $this->sessionRepository->count());
    }

    public function testConcurrentFirstLoadTokensOnlyMatchTheirOwnCookie(): void
    {
        $app = $this->makeApp();
        $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');
        $csrf = $this->csrfService;
        $firstToken = $csrf->issuePreAuthToken();
        $secondToken = $csrf->issuePreAuthToken();

        $response = $this->post($app, '/auth/login', [
            'username' => 'PlayerOne',
            'password' => 'correct-horse',
            'cf-turnstile-response' => 'widget-token',
            '_csrf' => $csrf->preAuthCookieValue($firstToken),
        ], [CsrfService::COOKIE_NAME => $csrf->preAuthCookieValue($secondToken)]);

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"csrf_failed"', (string) $response->getBody());
        self::assertSame(0, $this->turnstile->calls);
        self::assertSame(0, $this->sessionRepository->count());
    }

    public function testSignedFieldValueMatchingTheCookieLogsIn(): void
    {
        $app = $this->makeApp();
        $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');
        $csrf = $this->csrfService;
        $token = $csrf->issuePreAuthToken();
        $signed = $csrf->preAuthCookieValue($token);

        $response = $this->post($app, '/auth/login', [
            'username' => 'PlayerOne',
            'password' => 'correct-horse',
            'cf-turnstile-response' => 'widget-token',
            '_csrf' => $signed,
        ], [CsrfService::COOKIE_NAME => $signed]);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"status":"ok"', (string) $response->getBody());
        self::assertSame(1, $this->turnstile->calls);
        self::assertSame(1, $this->sessionRepository->count());
    }

    public function testLogoutWithoutSessionCsrfFailsAndKeepsSession(): void
    {
        $app = $this->makeApp();
        $created = $this->sessionService->create(42, 'password');

        $response = $this->post(
            $app,
            '/auth/logout',
            [],
            [SessionService::COOKIE_NAME => $created->rawToken],
            false,
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"csrf_failed"', (string) $response->getBody());
        self::assertNotNull($this->sessionService->find($created->rawToken));
    }
}
