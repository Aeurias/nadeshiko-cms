<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App\Support;

use App\App\Http\AuthHandlers;
use App\App\Routes;
use App\App\Wiring\AuthHandlerDependencies;
use App\Auth\PasswordPolicy;
use App\Auth\SecurityEventRepositoryInterface;
use App\Auth\TokenService;
use App\Auth\WebsiteBanRepositoryInterface;
use App\Mail\EmailTokenLinkFactory;
use App\Mail\MailerInterface;
use App\RateLimit\RateLimiterInterface;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Tests\Auth\InMemorySessionRepository;
use Closure;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\App as SlimApplication;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

require_once __DIR__ . '/HandlerFakes.php';

abstract class HandlerTestCase extends TestCase
{
    protected DateTimeImmutable $now;

    protected FakeAccountRepository $accounts;

    protected InMemorySessionRepository $sessionRepository;

    protected SessionService $sessionService;

    protected FakeTurnstile $turnstile;

    protected FakeTokenRepository $tokenRepository;

    protected TokenService $tokenService;

    protected CsrfService $csrfService;

    /**
     * @var list<array{username: string, salt: string, verifier: string}>
     */
    protected array $createdAccounts = [];

    protected string $lastTemplate = '';

    /**
     * @var array<string, mixed>
     */
    protected array $lastPageData = [];

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-12-16T12:00:00+00:00');
        $this->createdAccounts = [];
        $this->lastTemplate = '';
        $this->lastPageData = [];
    }

    /**
     * @return SlimApplication<ContainerInterface|null>
     */
    protected function makeApp(
        bool $turnstileSuccess = true,
        bool $withSeams = true,
        ?MailerInterface $mailer = null,
        ?EmailTokenLinkFactory $emailLinks = null,
        ?RateLimiterInterface $rateLimiter = null,
        ?Closure $storedEmailLookup = null,
        ?SecurityEventRepositoryInterface $securityEvents = null,
        ?WebsiteBanRepositoryInterface $websiteBans = null,
    ): SlimApplication {
        $this->accounts = new FakeAccountRepository();
        $this->sessionRepository = new InMemorySessionRepository();
        $this->turnstile = new FakeTurnstile($turnstileSuccess);
        $clock = fn (): DateTimeImmutable => $this->now;
        $this->tokenService = new TokenService($clock);
        $this->sessionService = new SessionService($this->sessionRepository, $clock, $this->tokenService);
        $this->tokenRepository = new FakeTokenRepository($clock);
        $this->csrfService = new CsrfService(static fn (): string => 'test-app-key');

        $createAccount = function (string $canonicalUsername, string $salt, string $verifier): int {
            $this->createdAccounts[] = [
                'username' => $canonicalUsername,
                'salt' => $salt,
                'verifier' => $verifier,
            ];

            return $this->accounts->createAccount($canonicalUsername, $salt, $verifier);
        };

        $pageRenderer = function (string $template, array $data): string {
            $this->lastTemplate = $template;
            $this->lastPageData = $data;

            return 'PAGE:' . $template;
        };

        $handlers = new AuthHandlers(
            $this->accounts,
            $this->sessionService,
            $this->turnstile,
            new PasswordPolicy(),
            $this->tokenService,
            new AuthHandlerDependencies(
                tokenRepository: $withSeams ? $this->tokenRepository : null,
                createAccount: $withSeams ? $createAccount : null,
                pageRenderer: $pageRenderer,
                csrfService: $this->csrfService,
                mailer: $mailer,
                emailLinks: $emailLinks,
                rateLimiter: $rateLimiter,
                storedEmailLookup: $storedEmailLookup,
                securityEvents: $securityEvents,
                websiteBans: $websiteBans,
            ),
        );

        $app = AppFactory::create(new ResponseFactory());
        Routes::register($app, $handlers);

        return $app;
    }

    /**
     * @param SlimApplication<ContainerInterface|null> $app
     * @param array<string, mixed> $body
     * @param array<string, string> $cookies
     */
    protected function post(
        SlimApplication $app,
        string $path,
        array $body = [],
        array $cookies = [],
        bool $withValidCsrf = true,
        ?string $remoteAddr = null,
        string $userAgent = '',
        ?string $accept = null,
    ): ResponseInterface {
        if (
            $withValidCsrf
            && isset($this->csrfService)
            && !array_key_exists('_csrf', $body)
            && !array_key_exists('csrf_token', $body)
        ) {
            $token = $this->csrfService->issuePreAuthToken();
            $body['_csrf'] = $token;
            if (!array_key_exists(CsrfService::COOKIE_NAME, $cookies)) {
                $cookies[CsrfService::COOKIE_NAME] = $this->csrfService->preAuthCookieValue($token);
            }
        }

        $request = (new ServerRequestFactory())->createServerRequest('POST', $path, [
                'REMOTE_ADDR' => $remoteAddr ?? '127.0.0.1',
            ])
            ->withParsedBody($body)
            ->withCookieParams($cookies);
        if ($userAgent !== '') {
            $request = $request->withHeader('User-Agent', $userAgent);
        }
        if ($accept !== null) {
            $request = $request->withHeader('Accept', $accept);
        }

        return $app->handle($request);
    }

    /**
     * @param SlimApplication<ContainerInterface|null> $app
     */
    protected function get(SlimApplication $app, string $path): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', $path);

        return $app->handle($request);
    }
}
