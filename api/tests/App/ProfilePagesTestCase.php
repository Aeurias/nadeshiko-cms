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
use App\App\Http\ProfileCharactersHandler;
use App\App\Http\ProfileSessionResolver;
use App\App\Http\ProfileSessionsHandler;
use App\App\Http\SecurityActivityHandler;
use App\Auth\TokenService;
use App\Characters\BotExclusionService;
use App\Session\CreatedSession;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Tests\Auth\InMemorySessionRepository;
use DateTimeImmutable;
use App\Tests\Support\TemplatesDirectory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

abstract class ProfilePagesTestCase extends TestCase
{
    protected DateTimeImmutable $now;

    protected InMemorySessionRepository $sessionRepository;

    protected SessionService $sessionService;

    protected CsrfService $csrfService;

    protected ProfileSessionResolver $resolver;

    protected ProfileSessionsHandler $sessionsHandler;

    protected ProfileFakeAccountRepository $accountRepository;

    protected HttpSupport $httpForSessions;

    protected AuthPageRenderer $pagesForSessions;

    protected ProfileCharactersHandler $charactersHandler;

    protected SecurityActivityHandler $securityHandler;

    protected ProfileFakeCharacterRepository $characterRepository;

    protected ProfileFakeBotExclusionRepository $botRepository;

    protected ProfileFakeSecurityEventRepository $securityRepository;

    protected string $lastTemplate = '';

    /**
     * @var array<string, mixed>
     */
    protected array $lastPageData = [];

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-12-16T12:00:00+00:00');
        $this->lastTemplate = '';
        $this->lastPageData = [];

        $this->sessionRepository = new InMemorySessionRepository(fn (): DateTimeImmutable => $this->now);
        $clock = fn (): DateTimeImmutable => $this->now;
        $this->sessionService = new SessionService(
            $this->sessionRepository,
            $clock,
            new TokenService($clock),
        );
        $this->csrfService = new CsrfService(static fn (): string => 'test-app-key');
        $http = new HttpSupport($this->csrfService, $this->sessionService, new ProfileFakeTurnstile());
        $this->resolver = new ProfileSessionResolver($this->sessionService, $http);

        $pageRenderer = function (string $template, array $data): string {
            $this->lastTemplate = $template;
            $this->lastPageData = $data;

            return 'PAGE:' . $template;
        };
        $pages = new AuthPageRenderer($this->csrfService, $pageRenderer);

        $this->accountRepository = new ProfileFakeAccountRepository();
        $this->sessionsHandler = new ProfileSessionsHandler(
            $this->sessionService,
            $this->sessionRepository,
            $http,
            $pages,
            $this->resolver,
            $this->accountRepository,
        );
        $this->httpForSessions = $http;
        $this->pagesForSessions = $pages;

        $this->characterRepository = new ProfileFakeCharacterRepository();
        $this->botRepository = new ProfileFakeBotExclusionRepository();
        $this->charactersHandler = new ProfileCharactersHandler(
            $this->resolver,
            $this->characterRepository,
            new BotExclusionService($this->botRepository),
            $pages,
        );

        $this->securityRepository = new ProfileFakeSecurityEventRepository();
        $this->securityHandler = new SecurityActivityHandler(
            $this->resolver,
            $this->securityRepository,
            $pages,
        );
    }

    protected function response(): ResponseInterface
    {
        return (new ResponseFactory())->createResponse();
    }

    /**
     * @param array<string, string> $cookies
     */
    protected function getRequest(string $path, array $cookies = []): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', $path, [
                'REMOTE_ADDR' => '127.0.0.1',
            ])
            ->withCookieParams($cookies);
    }

    /**
     * @param array<string, string> $cookies
     * @param array<string, mixed> $body
     */
    protected function postRequest(string $path, array $cookies, array $body): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('POST', $path, [
                'REMOTE_ADDR' => '127.0.0.1',
            ])
            ->withCookieParams($cookies)
            ->withParsedBody($body);
    }

    protected function markStepUp(CreatedSession $created): void
    {
        $this->sessionService->markStepUp($created->rawToken);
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

    /**
     * @param array<mixed> $maps
     * @return array<string, mixed>
     */
    protected function mapForUserAgent(array $maps, string $userAgent): array
    {
        foreach ($maps as $map) {
            if (is_array($map) && ($map['user_agent'] ?? null) === $userAgent) {
                /** @var array<string, mixed> $map */
                return $map;
            }
        }

        self::fail('No session map for user agent ' . $userAgent . '.');
    }

    /**
     * @param array<mixed> $maps
     * @return array<string, mixed>
     */
    protected function mapForName(array $maps, string $name): array
    {
        foreach ($maps as $map) {
            if (is_array($map) && ($map['name'] ?? null) === $name) {
                /** @var array<string, mixed> $map */
                return $map;
            }
        }

        self::fail('No character map for name ' . $name . '.');
    }

    protected function templatesPath(): string
    {
        return TemplatesDirectory::path();
    }
}
