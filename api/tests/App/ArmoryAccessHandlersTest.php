<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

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
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use App\Tests\App\Support\ArmoryHandlersTestCase;
use App\Tests\App\Support\ArmoryFakeBotExclusionRepository;
use App\Tests\App\Support\ArmoryFakeCharacterRepository;
use App\Tests\App\Support\ArmoryFakeSiteSettingsRepository;
use App\Tests\App\Support\ArmoryFakeTurnstile;

final class ArmoryAccessHandlersTest extends ArmoryHandlersTestCase
{
    public function testUnauthenticatedRequestsGet401ForEveryArmoryEntry(): void
    {
        $detail = $this->detailHandler->show($this->getRequest('/armory/character/501'), $this->response(), 501);
        self::assertSame(401, $detail->getStatusCode());
        self::assertSame('application/json', $detail->getHeaderLine('Content-Type'));
        self::assertStringContainsString('"error":"authentication_required"', (string) $detail->getBody());

        $guild = $this->guildHandler->show($this->getRequest('/armory/guild/77'), $this->response(), 77);
        self::assertSame(401, $guild->getStatusCode());
        self::assertStringContainsString('"error":"authentication_required"', (string) $guild->getBody());

        $searchForm = $this->searchHandler->show($this->getRequest('/armory/search'), $this->response());
        self::assertSame(401, $searchForm->getStatusCode());
        self::assertStringContainsString('"error":"authentication_required"', (string) $searchForm->getBody());

        $search = $this->searchHandler->search(
            $this->getRequest('/armory/search', [], ['q' => 'Jaina']),
            $this->response(),
        );
        self::assertSame(401, $search->getStatusCode());
        self::assertStringContainsString('"error":"authentication_required"', (string) $search->getBody());

        self::assertSame('', $this->lastTemplate);
    }

    public function testPublicVisibilityAllowsUnauthenticatedArmoryAccess(): void
    {
        $settings = $this->settingsService('public');
        $botService = new BotExclusionService($this->botRepository);
        $detailHandler = new CharacterDetailHandler($this->resolver, $this->characterRepository, $botService, $this->pages, $settings);
        $guildHandler = new GuildViewerHandler($this->resolver, $this->characterRepository, $this->pages, $settings);
        $searchHandler = new ArmorySearchHandler($this->resolver, $this->characterRepository, $botService, $this->pages, $settings);

        $detail = $detailHandler->show($this->getRequest('/armory/character/501'), $this->response(), 501);
        self::assertSame(200, $detail->getStatusCode());
        self::assertStringContainsString('Arthas', (string) $detail->getBody());

        $botDetail = $detailHandler->show($this->getRequest('/armory/character/504'), $this->response(), 504);
        self::assertSame(404, $botDetail->getStatusCode());
        self::assertStringContainsString('"error":"character_not_found"', (string) $botDetail->getBody());

        $guild = $guildHandler->show($this->getRequest('/armory/guild/77'), $this->response(), 77);
        self::assertSame(200, $guild->getStatusCode());
        self::assertStringContainsString('Jaina', (string) $guild->getBody());
        // Bots are listed on a guild page: it is a social list, not an online count.
        self::assertStringContainsString('Botty', (string) $guild->getBody());

        $searchForm = $searchHandler->show($this->getRequest('/armory/search'), $this->response());
        self::assertSame(200, $searchForm->getStatusCode());
        self::assertStringContainsString('Armory search', (string) $searchForm->getBody());

        $search = $searchHandler->search(
            $this->getRequest('/armory/search', [], ['q' => 'Jaina']),
            $this->response(),
        );
        self::assertSame(200, $search->getStatusCode());
        self::assertStringContainsString('/armory/character/502', (string) $search->getBody());

        $botSearch = $searchHandler->search(
            $this->getRequest('/armory/search', [], ['q' => 'Botty']),
            $this->response(),
        );
        self::assertSame(200, $botSearch->getStatusCode());
        self::assertSame('No character found.', $this->lastPageData['error'] ?? null);
    }

    public function testAllowlistAndSignedInVisibilityStillRequireSession(): void
    {
        foreach (['allowlist', 'signed_in', null] as $visibility) {
            $settings = $this->settingsService($visibility);
            $botService = new BotExclusionService($this->botRepository);
            $detailHandler = new CharacterDetailHandler($this->resolver, $this->characterRepository, $botService, $this->pages, $settings);
            $guildHandler = new GuildViewerHandler($this->resolver, $this->characterRepository, $this->pages, $settings);
            $searchHandler = new ArmorySearchHandler($this->resolver, $this->characterRepository, $botService, $this->pages, $settings);

            $detail = $detailHandler->show($this->getRequest('/armory/character/501'), $this->response(), 501);
            self::assertSame(401, $detail->getStatusCode());

            $guild = $guildHandler->show($this->getRequest('/armory/guild/77'), $this->response(), 77);
            self::assertSame(401, $guild->getStatusCode());

            $searchForm = $searchHandler->show($this->getRequest('/armory/search'), $this->response());
            self::assertSame(401, $searchForm->getStatusCode());
        }
    }
}
