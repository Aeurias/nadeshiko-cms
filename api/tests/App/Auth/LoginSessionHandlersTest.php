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
use Slim\Psr7\Factory\ServerRequestFactory;
use App\Tests\App\Support\FakeWebsiteBans;

final class LoginSessionHandlersTest extends HandlerTestCase
{
    public function testHtmlLogoutRedirectsToTheSignInPage(): void
    {
        $app = $this->makeApp();
        $created = $this->sessionService->create(42, 'password');
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/auth/logout')
            ->withHeader('Accept', 'text/html')
            ->withCookieParams([SessionService::COOKIE_NAME => $created->rawToken])
            ->withParsedBody(['_csrf' => $created->rawCsrfToken]);

        $response = $app->handle($request);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/auth/login', $response->getHeaderLine('Location'));
        self::assertNull($this->sessionService->find($created->rawToken));
    }

    public function testLogoutDestroysSessionAndClearsCookie(): void
    {
        $app = $this->makeApp();
        $created = $this->sessionService->create(42, 'password');
        self::assertSame(1, $this->sessionRepository->count());

        $response = $this->post(
            $app,
            '/auth/logout',
            ['_csrf' => $created->rawCsrfToken],
            [SessionService::COOKIE_NAME => $created->rawToken],
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertNull($this->sessionService->find($created->rawToken));
        self::assertSame(0, $this->sessionRepository->count());
        $cookie = $response->getHeaderLine('Set-Cookie');
        self::assertStringContainsString('__Host-wow-session=;', $cookie);
        self::assertStringContainsString('Expires=Thu, 01 Jan 1970 00:00:01 GMT', $cookie);
    }

    public function testLoginDeliversSessionCsrfTokenUsableForLogout(): void
    {
        $app = $this->makeApp();
        $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');

        $login = $this->post($app, '/auth/login', [
            'username' => 'PlayerOne',
            'password' => 'correct-horse',
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertSame(200, $login->getStatusCode());
        $payload = json_decode((string) $login->getBody(), true);
        self::assertIsArray($payload);
        $csrfToken = $payload['csrf_token'] ?? null;
        self::assertIsString($csrfToken);

        self::assertSame(1, preg_match('/__Host-wow-session=([^;]+);/', $login->getHeaderLine('Set-Cookie'), $matches));
        $sessionToken = $matches[1];
        self::assertNotNull($this->sessionService->find($sessionToken));

        $logout = $this->post(
            $app,
            '/auth/logout',
            ['_csrf' => $csrfToken],
            [SessionService::COOKIE_NAME => $sessionToken],
            false,
        );

        self::assertSame(200, $logout->getStatusCode());
        self::assertNull($this->sessionService->find($sessionToken));
        self::assertSame(0, $this->sessionRepository->count());
    }

    public function testLoginWithValidPriorSessionRevokesItAndNewSessionWorksForLogout(): void
    {
        $app = $this->makeApp();
        $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');
        $prior = $this->sessionService->create(99, 'password');
        self::assertSame(1, $this->sessionRepository->count());

        $login = $this->post(
            $app,
            '/auth/login',
            [
                'username' => 'PlayerOne',
                'password' => 'correct-horse',
                'cf-turnstile-response' => 'widget-token',
                '_csrf' => $prior->rawCsrfToken,
            ],
            [SessionService::COOKIE_NAME => $prior->rawToken],
            false,
        );

        self::assertSame(200, $login->getStatusCode());
        self::assertNull($this->sessionService->find($prior->rawToken));
        self::assertSame(1, $this->sessionRepository->count());

        self::assertSame(1, preg_match('/__Host-wow-session=([^;]+);/', $login->getHeaderLine('Set-Cookie'), $matches));
        $newSessionToken = $matches[1];
        self::assertNotSame($prior->rawToken, $newSessionToken);
        self::assertNotNull($this->sessionService->find($newSessionToken));

        $payload = json_decode((string) $login->getBody(), true);
        self::assertIsArray($payload);
        $newCsrfToken = $payload['csrf_token'] ?? null;
        self::assertIsString($newCsrfToken);

        $logout = $this->post(
            $app,
            '/auth/logout',
            ['_csrf' => $newCsrfToken],
            [SessionService::COOKIE_NAME => $newSessionToken],
            false,
        );

        self::assertSame(200, $logout->getStatusCode());
        self::assertNull($this->sessionService->find($newSessionToken));
        self::assertSame(0, $this->sessionRepository->count());
    }

    public function testLoginWithInvalidPriorSessionCookieStillSucceeds(): void
    {
        $app = $this->makeApp();
        $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');

        $login = $this->post(
            $app,
            '/auth/login',
            [
                'username' => 'PlayerOne',
                'password' => 'correct-horse',
                'cf-turnstile-response' => 'widget-token',
            ],
            [SessionService::COOKIE_NAME => 'not-a-valid-session-token'],
        );

        self::assertSame(200, $login->getStatusCode());
        self::assertSame(1, $this->sessionRepository->count());
        self::assertSame(1, preg_match('/__Host-wow-session=([^;]+);/', $login->getHeaderLine('Set-Cookie'), $matches));
        self::assertNotNull($this->sessionService->find($matches[1]));
    }
}
