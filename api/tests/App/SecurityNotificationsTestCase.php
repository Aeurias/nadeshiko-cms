<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Http\AuthPageRenderer;
use App\App\Http\HttpSupport;
use App\App\Http\LoginHandler;
use App\App\Http\PasswordChangeHandler;
use App\Auth\PasswordPolicy;
use App\Auth\TokenService;
use App\Session\CreatedSession;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Tests\Auth\InMemorySessionRepository;
use Closure;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

abstract class SecurityNotificationsTestCase extends TestCase
{
    protected const int ACCOUNT_ID = 42;

    protected const string CANONICAL_USERNAME = 'HERO';

    protected const string STORED_EMAIL = 'hero@example.com';

    protected const string CURRENT_PASSWORD = 'old-secret-1';

    protected const string NEW_PASSWORD = 'new-secret-99';

    protected DateTimeImmutable $now;

    protected SecNotifFakeAccountRepository $accounts;

    protected SecNotifFakeCmsAccountRepository $cmsAccounts;

    protected SecNotifFakeTokenRepository $tokenRepository;

    protected SecNotifFakeMailer $mailer;

    protected SecNotifFakeSecurityEventRepository $securityEvents;

    protected SessionService $sessionService;

    protected TokenService $tokenService;

    protected CsrfService $csrfService;

    protected HttpSupport $http;

    protected AuthPageRenderer $pages;

    protected string $lastTemplate = '';

    /** @var array<string, mixed> */
    protected array $lastPageData = [];

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-12-16T12:00:00+00:00');
        $this->lastTemplate = '';
        $this->lastPageData = [];

        $this->accounts = new SecNotifFakeAccountRepository();
        $this->cmsAccounts = new SecNotifFakeCmsAccountRepository($this->now);
        $this->mailer = new SecNotifFakeMailer();
        $this->securityEvents = new SecNotifFakeSecurityEventRepository($this->now);

        $clock = fn (): DateTimeImmutable => $this->now;
        $this->tokenService = new TokenService($clock);
        $this->sessionService = new SessionService(new InMemorySessionRepository(), $clock, $this->tokenService);
        $this->tokenRepository = new SecNotifFakeTokenRepository($clock);
        $this->csrfService = new CsrfService(static fn (): string => 'test-app-key');
        $this->http = new HttpSupport($this->csrfService, $this->sessionService, new SecNotifFakeTurnstile());

        $pageRenderer = function (string $template, array $data): string {
            $this->lastTemplate = $template;
            $this->lastPageData = $data;

            return 'PAGE:' . $template;
        };
        $this->pages = new AuthPageRenderer($this->csrfService, $pageRenderer);
    }

    /**
     * @return Closure(string): ?string
     */
    protected function storedEmailLookup(): Closure
    {
        return static fn (string $username): ?string => $username === self::CANONICAL_USERNAME
            ? self::STORED_EMAIL
            : null;
    }

    protected function makeLoginHandler(
        bool $withSecurityEvents = true,
        ?Closure $storedEmailLookup = null,
    ): LoginHandler {
        return new LoginHandler(
            $this->accounts,
            $this->sessionService,
            $this->http,
            $this->pages,
            $withSecurityEvents ? $this->securityEvents : null,
            null,
            null,
            mailer: $this->mailer,
            storedEmailLookup: $storedEmailLookup ?? $this->storedEmailLookup(),
        );
    }

    protected function loginAs(string $username, string $password, string $ip, ?LoginHandler $handler = null): ResponseInterface
    {
        $csrfToken = $this->csrfService->issuePreAuthToken();

        return ($handler ?? $this->makeLoginHandler())->login(
            $this->postRequest(
                '/auth/login',
                [CsrfService::COOKIE_NAME => $this->csrfService->preAuthCookieValue($csrfToken)],
                [
                    'username' => $username,
                    'password' => $password,
                    'cf-turnstile-response' => 'widget-token',
                    '_csrf' => $csrfToken,
                ],
                $ip,
            ),
            $this->response(),
        );
    }

    protected function changePassword(): ResponseInterface
    {
        $created = $this->sessionService->create(self::ACCOUNT_ID, 'password');
        $handler = new PasswordChangeHandler(
            $this->accounts,
            $this->sessionService,
            $this->http,
            $this->pages,
            new PasswordPolicy(),
            $this->securityEvents,
            mailer: $this->mailer,
            storedEmailLookup: $this->storedEmailLookup(),
        );

        return $handler->change(
            $this->postRequest(
                '/auth/password/change',
                $this->sessionCookies($created),
                [
                    '_csrf' => $created->rawCsrfToken,
                    'current_password' => self::CURRENT_PASSWORD,
                    'password' => self::NEW_PASSWORD,
                    'password_confirmation' => self::NEW_PASSWORD,
                ],
            ),
            $this->response(),
        );
    }

    protected function response(): ResponseInterface
    {
        return (new ResponseFactory())->createResponse();
    }

    /**
     * @param array<string, string> $cookies
     * @param array<string, mixed> $body
     */
    protected function postRequest(
        string $path,
        array $cookies = [],
        array $body = [],
        string $ip = '203.0.113.9',
        string $userAgent = 'TestBrowser/1.0',
    ): ServerRequestInterface {
        return (new ServerRequestFactory())->createServerRequest('POST', $path, [
                'REMOTE_ADDR' => $ip,
            ])
            ->withHeader('User-Agent', $userAgent)
            ->withCookieParams($cookies)
            ->withParsedBody($body);
    }

    /**
     * @return array<string, string>
     */
    protected function sessionCookies(CreatedSession $created): array
    {
        return [
            SessionService::COOKIE_NAME => $created->rawToken,
            CsrfService::SESSION_CSRF_COOKIE_NAME => $created->rawCsrfToken,
        ];
    }
}
