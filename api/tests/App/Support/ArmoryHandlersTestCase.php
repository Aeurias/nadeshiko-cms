<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App\Support;

use App\App\Http\ArmorySearchHandler;
use App\App\Http\AuthPageRenderer;
use App\App\Http\CharacterDetailHandler;
use App\App\Http\GuildViewerHandler;
use App\App\Http\HttpSupport;
use App\App\Http\ProfileSessionResolver;
use App\Auth\TokenService;
use App\Auth\TurnstileVerificationResult;
use App\Auth\TurnstileVerifierInterface;
use App\Characters\BotExclusionRepositoryInterface;
use App\Characters\BotExclusionService;
use App\Characters\CharacterRecord;
use App\Characters\CharacterRepositoryInterface;
use App\Session\CreatedSession;
use App\Settings\SettingsEncryption;
use App\Settings\SiteSettingRecord;
use App\Settings\SiteSettingsRepositoryInterface;
use App\Settings\SiteSettingsService;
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
use Slim\Views\Twig;

require_once __DIR__ . '/HandlerFakes.php';

abstract class ArmoryHandlersTestCase extends TestCase
{
    protected DateTimeImmutable $now;

    protected SessionService $sessionService;

    protected CsrfService $csrfService;

    protected ProfileSessionResolver $resolver;

    protected AuthPageRenderer $pages;

    protected CharacterDetailHandler $detailHandler;

    protected GuildViewerHandler $guildHandler;

    protected ArmorySearchHandler $searchHandler;

    protected ArmoryFakeCharacterRepository $characterRepository;

    protected ArmoryFakeBotExclusionRepository $botRepository;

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

        $sessionRepository = new InMemorySessionRepository();
        $clock = fn (): DateTimeImmutable => $this->now;
        $this->sessionService = new SessionService(
            $sessionRepository,
            $clock,
            new TokenService($clock),
        );
        $this->csrfService = new CsrfService(static fn (): string => 'test-app-key');
        $http = new HttpSupport($this->csrfService, $this->sessionService, new ArmoryFakeTurnstile());
        $this->resolver = new ProfileSessionResolver($this->sessionService, $http);

        $pageRenderer = function (string $template, array $data): string {
            $this->lastTemplate = $template;
            $this->lastPageData = $data;

            $view = Twig::create($this->templatesPath(), [
                'cache' => false,
                'autoescape' => 'html',
            ]);
            $pageResponse = $this->response();
            $view->render($pageResponse, $template, $data);
            $pageResponse->getBody()->rewind();

            return (string) $pageResponse->getBody();
        };
        $this->pages = new AuthPageRenderer($this->csrfService, $pageRenderer);

        $this->characterRepository = new ArmoryFakeCharacterRepository();
        $this->botRepository = new ArmoryFakeBotExclusionRepository();
        $botService = new BotExclusionService($this->botRepository);

        $this->detailHandler = new CharacterDetailHandler(
            $this->resolver,
            $this->characterRepository,
            $botService,
            $this->pages,
        );
        $this->guildHandler = new GuildViewerHandler(
            $this->resolver,
            $this->characterRepository,
            $botService,
            $this->pages,
        );
        $this->searchHandler = new ArmorySearchHandler(
            $this->resolver,
            $this->characterRepository,
            $botService,
            $this->pages,
        );

        $this->seedCharacters();
    }

    protected function settingsService(?string $visibility): SiteSettingsService
    {
        $service = new SiteSettingsService(
            new ArmoryFakeSiteSettingsRepository(),
            new SettingsEncryption(static fn (): string => 'armory-test-key-0123456789abcdef'),
        );
        if ($visibility !== null) {
            $service->setPlain('armory.visibility', $visibility);
        }

        return $service;
    }

    protected function seedCharacters(): void
    {
        $this->characterRepository->records = [
            new CharacterRecord(
                guid: 501,
                accountId: 42,
                name: 'Arthas',
                level: 80,
                classId: 6,
                raceId: 1,
                gender: 0,
                guildId: 77,
                online: true,
                totalTimeSeconds: 7384,
                guildRank: 0,
            ),
            new CharacterRecord(
                guid: 502,
                accountId: 43,
                name: 'Jaina',
                level: 79,
                classId: 8,
                raceId: 10,
                gender: 1,
                guildId: 77,
                online: false,
                totalTimeSeconds: 3600,
                guildRank: 2,
            ),
            new CharacterRecord(
                guid: 503,
                accountId: 44,
                name: 'Thrall',
                level: 80,
                classId: 7,
                raceId: 2,
                gender: 0,
                guildId: 77,
                online: false,
                totalTimeSeconds: 7200,
            ),
            new CharacterRecord(
                guid: 504,
                accountId: 45,
                name: 'Botty',
                level: 10,
                classId: 8,
                raceId: 10,
                gender: 1,
                guildId: 77,
                online: false,
                totalTimeSeconds: 60,
            ),
            new CharacterRecord(
                guid: 505,
                accountId: 46,
                name: 'Accountbot',
                level: 20,
                classId: 1,
                raceId: 1,
                gender: 0,
                guildId: 77,
                online: true,
                totalTimeSeconds: 3600,
            ),
            new CharacterRecord(
                guid: 506,
                accountId: 47,
                name: 'Sylvanas',
                level: 80,
                classId: 4,
                raceId: 5,
                gender: 1,
                guildId: null,
                online: true,
                totalTimeSeconds: 3661,
            ),
            new CharacterRecord(
                guid: 507,
                accountId: 48,
                name: 'Ghostbot',
                level: 5,
                classId: 4,
                raceId: 7,
                gender: 0,
                guildId: 88,
                online: false,
                totalTimeSeconds: 0,
            ),
        ];
        $this->characterRepository->achievementsByGuid[501] = [
            ['achievement' => 6, 'created_at' => '1700000000'],
            ['achievement' => 123, 'created_at' => '2026-12-01 10:11:12'],
        ];
        $this->botRepository->excludedGuids = [504, 507];
        $this->botRepository->excludedAccountIds = [46];
    }

    protected function response(): ResponseInterface
    {
        return (new ResponseFactory())->createResponse();
    }

    /**
     * @param array<string, string> $cookies
     * @param array<string, string> $query
     */
    protected function getRequest(string $path, array $cookies = [], array $query = []): ServerRequestInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', $path, [
            'REMOTE_ADDR' => '127.0.0.1',
        ])->withCookieParams($cookies);

        return $query === [] ? $request : $request->withQueryParams($query);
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

    protected function templatesPath(): string
    {
        return TemplatesDirectory::path();
    }
}
