<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Http\AuthPageRenderer;
use App\App\Http\FailClosedTurnstileVerifier;
use App\App\Http\HttpSupport;
use App\App\Http\PlayerToolsHandler;
use App\App\Http\ProfileSessionResolver;
use App\Auth\TokenService;
use App\Characters\BotExclusionService;
use App\Characters\CharacterRecord;
use App\RateLimit\InMemoryRateLimiter;
use App\RateLimit\ProgressiveDelayPolicy;
use App\Session\CreatedSession;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Settings\SettingsEncryption;
use App\Settings\SiteSettingsService;
use App\Tests\Auth\InMemorySessionRepository;
use App\Tests\Tool\FakeAuditRepository;
use App\Tests\Tool\FakeCharacterRepository;
use App\Tests\Tool\FakeExecutor;
use App\Tool\CharacterDumpTool;
use App\Tool\CustomiseTool;
use App\Tool\DeletedRestoreTool;
use App\Tool\ItemRestoreTool;
use App\Tool\MailReturnTool;
use App\Tool\RaceChangeTool;
use App\Tool\RenameTool;
use App\Tool\SoapGateway;
use App\Tool\UnstuckTool;
use DateTimeImmutable;
use App\Tests\Support\TemplatesDirectory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

abstract class PlayerToolsTestCase extends TestCase
{
    protected DateTimeImmutable $now;

    protected FakeExecutor $executor;

    protected FakeAuditRepository $audit;

    protected FakeCharacterRepository $characters;

    protected SoapGateway $gateway;

    protected SessionService $sessionService;

    protected CsrfService $csrfService;

    protected HttpSupport $http;

    protected ProfileSessionResolver $resolver;

    protected AuthPageRenderer $pages;

    protected InMemoryRateLimiter $limiter;

    protected PlayerToolsHandler $handler;

    protected PlayerToolsFakeBotExclusionRepository $botRepository;

    protected SiteSettingsService $settings;

    protected PlayerToolsFakeSettingsRepository $settingsRepository;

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

        $this->executor = new FakeExecutor();
        $this->audit = new FakeAuditRepository();
        $this->characters = new FakeCharacterRepository();
        $this->characters->add($this->character(guid: 11, accountId: 42, name: 'Testname'));
        $this->characters->add($this->character(guid: 12, accountId: 99, name: 'Othername'));

        $clock = fn (): DateTimeImmutable => $this->now;
        $this->gateway = new SoapGateway($this->executor, $this->audit, $clock);

        $this->sessionService = new SessionService(
            new InMemorySessionRepository(),
            $clock,
            new TokenService($clock),
        );
        $this->csrfService = new CsrfService(static fn (): string => 'test-app-key');
        $this->limiter = new InMemoryRateLimiter(new ProgressiveDelayPolicy($clock));
        $this->http = new HttpSupport(
            $this->csrfService,
            $this->sessionService,
            new FailClosedTurnstileVerifier(),
            $this->limiter,
        );
        $this->resolver = new ProfileSessionResolver($this->sessionService, $this->http);

        $pageRenderer = function (string $template, array $data): string {
            $this->lastTemplate = $template;
            $this->lastPageData = $data;

            return 'PAGE:' . $template;
        };
        $this->pages = new AuthPageRenderer($this->csrfService, $pageRenderer);
        $this->botRepository = new PlayerToolsFakeBotExclusionRepository();
        $this->settingsRepository = new PlayerToolsFakeSettingsRepository();
        $this->settings = new SiteSettingsService(
            $this->settingsRepository,
            new SettingsEncryption(static fn (): string => 'player-tools-test-key-0123456789abcdef'),
        );

        $this->handler = $this->makeHandler();
    }

    protected function makeHandler(?BotExclusionService $bots = null): PlayerToolsHandler
    {
        return new PlayerToolsHandler(
            $this->resolver,
            $this->http,
            $this->characters,
            new UnstuckTool($this->characters, $this->gateway),
            new MailReturnTool($this->characters, $this->gateway),
            new ItemRestoreTool($this->characters, $this->gateway),
            new CharacterDumpTool($this->characters, $this->gateway),
            $this->pages,
            $bots,
            new RenameTool($this->characters, $this->gateway),
            new CustomiseTool($this->characters, $this->gateway),
            new RaceChangeTool($this->characters, $this->gateway),
            new DeletedRestoreTool($this->gateway),
            $this->audit,
            $this->settings,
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

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    protected function signedInBody(CreatedSession $created, array $values): array
    {
        return ['_csrf' => $created->rawCsrfToken, ...$values];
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

    protected function character(int $guid, int $accountId, string $name): CharacterRecord
    {
        return new CharacterRecord(
            guid: $guid,
            accountId: $accountId,
            name: $name,
            level: 80,
            classId: 1,
            raceId: 1,
            gender: 0,
            guildId: null,
            online: false,
            totalTimeSeconds: 3600,
        );
    }

    protected function templatesPath(): string
    {
        return TemplatesDirectory::path();
    }
}
