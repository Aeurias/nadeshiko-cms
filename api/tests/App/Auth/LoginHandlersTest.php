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
use Slim\Psr7\Factory\ServerRequestFactory;
use App\Tests\App\Support\FakeRateLimiter;
use App\Tests\App\Support\FakeSecurityEventRepository;
use App\Tests\App\Support\HandlerTestCase;
use Slim\App as SlimApplication;
use App\Tests\App\Support\FakeWebsiteBans;

final class LoginHandlersTest extends HandlerTestCase
{
    public function testLoginSuccessSetsCookieAndCreatesSession(): void
    {
        $app = $this->makeApp();
        $account = $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');

        $response = $this->post($app, '/auth/login', [
            'username' => 'PlayerOne',
            'password' => 'correct-horse',
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"status":"ok"', (string) $response->getBody());
        $cookie = $response->getHeaderLine('Set-Cookie');
        self::assertStringContainsString('__Host-wow-session=', $cookie);
        self::assertStringContainsString('HttpOnly', $cookie);
        self::assertStringContainsString('Secure', $cookie);
        self::assertStringContainsString('SameSite=Lax', $cookie);
        self::assertStringContainsString('__Host-wow-csrf=;', $cookie);
        self::assertStringContainsString('Path=/', $cookie);
        self::assertSame(1, $this->sessionRepository->count());
        $body = (string) $response->getBody();
        self::assertStringNotContainsString('correct-horse', $body);
        self::assertStringNotContainsString(bin2hex($account->verifier), $body);
    }

    public function testBannedAccountCannotSignIn(): void
    {
        $bans = new FakeWebsiteBans(true);
        $app = $this->makeApp(websiteBans: $bans);
        $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');

        $response = $this->post($app, '/auth/login', [
            'username' => 'PlayerOne',
            'password' => 'correct-horse',
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('"error":"account_suspended"', (string) $response->getBody());
        self::assertSame('', $response->getHeaderLine('Set-Cookie'));
        self::assertSame(0, $this->sessionRepository->count());
    }

    public function testUnbannedAccountSignsInNormally(): void
    {
        $app = $this->makeApp(websiteBans: new FakeWebsiteBans(false));
        $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');

        $response = $this->post($app, '/auth/login', [
            'username' => 'PlayerOne',
            'password' => 'correct-horse',
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, $this->sessionRepository->count());
    }

    public function testLoginWrongPasswordIsGenericAndSetsNoCookie(): void
    {
        $app = $this->makeApp();
        $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');

        $response = $this->post($app, '/auth/login', [
            'username' => 'PlayerOne',
            'password' => 'wrong-password',
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('"error":"invalid_credentials"', (string) $response->getBody());
        self::assertSame([], $response->getHeader('Set-Cookie'));
        self::assertSame(0, $this->sessionRepository->count());
    }

    public function testLoginWrongPasswordAsABrowserFormRerendersWithTheUsernameKept(): void
    {
        $app = $this->makeApp();
        $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');

        $response = $this->post($app, '/auth/login', [
            'username' => 'PlayerOne',
            'password' => 'wrong-password',
            'cf-turnstile-response' => 'widget-token',
        ], accept: 'text/html');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('auth/login.twig', $this->lastTemplate);
        self::assertSame('The username or password is incorrect.', $this->lastPageData['error']);
        self::assertSame('PlayerOne', $this->lastPageData['values']['username']);
        self::assertStringNotContainsString('__Host-wow-session=', $response->getHeaderLine('Set-Cookie'));
        self::assertSame(0, $this->sessionRepository->count());
    }

    public function testLoginUnknownUserAsABrowserFormShowsTheSameMessage(): void
    {
        $app = $this->makeApp();

        $response = $this->post($app, '/auth/login', [
            'username' => 'Ghost',
            'password' => 'whatever1',
            'cf-turnstile-response' => 'widget-token',
        ], accept: 'text/html');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('auth/login.twig', $this->lastTemplate);
        self::assertSame('The username or password is incorrect.', $this->lastPageData['error']);
    }

    public function testLoginUnknownUserResponseMatchesWrongPasswordResponse(): void
    {
        $app = $this->makeApp();
        $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');

        $wrongPassword = $this->post($app, '/auth/login', [
            'username' => 'PlayerOne',
            'password' => 'wrong-password',
            'cf-turnstile-response' => 'widget-token',
        ]);
        $unknownUser = $this->post($app, '/auth/login', [
            'username' => 'Ghost',
            'password' => 'whatever1',
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertSame($wrongPassword->getStatusCode(), $unknownUser->getStatusCode());
        self::assertSame((string) $wrongPassword->getBody(), (string) $unknownUser->getBody());
        self::assertSame(0, $this->sessionRepository->count());
    }

    public function testLoginBindsTurnstileAction(): void
    {
        $app = $this->makeApp();
        $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');

        $response = $this->post($app, '/auth/login', [
            'username' => 'PlayerOne',
            'password' => 'correct-horse',
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('login', $this->turnstile->lastExpectedAction);
    }

    public function testTurnstileFailureBlocksLoginBeforeAccountLookup(): void
    {
        $app = $this->makeApp(turnstileSuccess: false);
        $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');

        $response = $this->post($app, '/auth/login', [
            'username' => 'PlayerOne',
            'password' => 'correct-horse',
            'cf-turnstile-response' => 'bad-token',
        ]);

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"verification_failed"', (string) $response->getBody());
        self::assertSame(1, $this->turnstile->calls);
        self::assertSame(0, $this->accounts->findCalls);
        self::assertSame(0, $this->sessionRepository->count());
    }

    public function testLoginPageSetsPreAuthCookieMatchingTemplateToken(): void
    {
        $app = $this->makeApp();

        $response = $this->get($app, '/auth/login');

        self::assertSame(200, $response->getStatusCode());
        $token = $this->lastPageData['csrf_token'] ?? null;
        self::assertIsString($token);
        $cookie = $response->getHeaderLine('Set-Cookie');
        self::assertStringContainsString('__Host-wow-csrf=', $cookie);
        self::assertStringContainsString('Path=/', $cookie);
        self::assertStringContainsString('Secure', $cookie);
        self::assertStringNotContainsString('HttpOnly', $cookie);
        self::assertStringContainsString('SameSite=Lax', $cookie);
        $firstPart = explode(';', $cookie)[0];
        $cookieValue = substr($firstPart, strlen('__Host-wow-csrf='));
        self::assertTrue($this->csrfService->verifyPreAuth($cookieValue, $token));
    }

    public function testLoginPageUsesTheSessionTokenWhenAlreadySignedIn(): void
    {
        // The form must carry the live session's CSRF token, since the
        // gate checks that first; the pre-auth pair would always fail.
        $app = $this->makeApp();
        $created = $this->sessionService->create(42, 'password');
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/auth/login')
            ->withCookieParams([
                SessionService::COOKIE_NAME => $created->rawToken,
                CsrfService::SESSION_CSRF_COOKIE_NAME => $created->rawCsrfToken,
            ]);

        $response = $app->handle($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($created->rawCsrfToken, $this->lastPageData['csrf_token'] ?? null);
    }

    public function testLoginPageWithoutALiveSessionStillRenders(): void
    {
        $app = $this->makeApp();
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/auth/login')
            ->withCookieParams([SessionService::COOKIE_NAME => 'not-a-live-token']);

        self::assertSame(200, $app->handle($request)->getStatusCode());
    }
}
