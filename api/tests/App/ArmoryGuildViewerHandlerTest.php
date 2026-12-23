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
use App\App\Http\OnlinePlayerList;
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

final class ArmoryGuildViewerHandlerTest extends ArmoryHandlersTestCase
{
    public function testGuildViewerShowsFullRosterWithMappedNames(): void
    {
        $current = $this->sessionService->create(42, 'password');

        $response = $this->guildHandler->show(
            $this->getRequest('/armory/guild/77', $this->sessionCookies($current)),
            $this->response(),
            77,
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('armory/guild.twig', $this->lastTemplate);
        self::assertSame(77, $this->characterRepository->lastGuildRosterId);
        self::assertSame(77, $this->lastPageData['guild_id'] ?? null);

        $members = $this->lastPageData['members'] ?? null;
        self::assertIsArray($members);
        // Bots are listed too: a guild is a social list, not an online count.
        self::assertCount(5, $members);
        self::assertSame(['Arthas', 'Thrall', 'Jaina', 'Accountbot', 'Botty'], array_column($members, 'name'));

        $arthas = $members[0] ?? null;
        self::assertIsArray($arthas);
        self::assertSame(501, $arthas['guid'] ?? null);
        self::assertSame('Death Knight', $arthas['class_name'] ?? null);
        self::assertSame('Human', $arthas['race_name'] ?? null);
        self::assertTrue($arthas['online'] ?? null);
        self::assertSame(0, $arthas['guild_rank'] ?? null);

        $thrall = $members[1] ?? null;
        self::assertIsArray($thrall);
        self::assertArrayHasKey('guild_rank', $thrall);
        self::assertNull($thrall['guild_rank']);

        $jaina = $members[2] ?? null;
        self::assertIsArray($jaina);
        self::assertSame(2, $jaina['guild_rank'] ?? null);

        $body = (string) $response->getBody();
        self::assertStringContainsString('Guild Master', $body);
        self::assertStringContainsString('Rank 2', $body);
        self::assertStringContainsString('—', $body);
        self::assertStringContainsString('Guild #77', $body);
        self::assertStringContainsString('5 members', $body);
        self::assertStringContainsString('/armory/character/501', $body);
        self::assertStringContainsString('Thrall', $body);
        self::assertStringContainsString('Jaina', $body);
        // Bots are listed too: a guild is a social list, not an online count.
        self::assertStringContainsString('Botty', $body);
        self::assertStringContainsString('Accountbot', $body);
    }

    public function testGuildRosterHidesBotsWhenTheGuildSwitchIsOn(): void
    {
        $settings = $this->settingsService(null);
        $settings->setPlain('bots.hide_guild', '1');
        $botService = new BotExclusionService($this->botRepository, $settings);
        $handler = new GuildViewerHandler(
            $this->resolver,
            $this->characterRepository,
            $this->pages,
            $settings,
            players: new OnlinePlayerList(null, $botService),
        );

        $current = $this->sessionService->create(42, 'password');
        $cookies = $this->sessionCookies($current);

        $response = $handler->show($this->getRequest('/armory/guild/77', $cookies), $this->response(), 77);

        self::assertSame(200, $response->getStatusCode());
        $members = $this->lastPageData['members'] ?? null;
        self::assertIsArray($members);
        self::assertSame(['Arthas', 'Thrall', 'Jaina'], array_column($members, 'name'));
    }

    public function testGuildRosterListsBotsByDefaultWithBotAwareWiring(): void
    {
        // Production wiring: bot-aware handler and player list,
        // both reading the same settings with no Player bots rows
        // stored. The guild surface defaults to listing everyone.
        $settings = $this->settingsService(null);
        $botService = new BotExclusionService($this->botRepository, $settings);
        $handler = new GuildViewerHandler(
            $this->resolver,
            $this->characterRepository,
            $this->pages,
            $settings,
            players: new OnlinePlayerList(null, $botService),
        );

        $current = $this->sessionService->create(42, 'password');
        $response = $handler->show($this->getRequest('/armory/guild/77', $this->sessionCookies($current)), $this->response(), 77);

        self::assertSame(200, $response->getStatusCode());
        $members = $this->lastPageData['members'] ?? null;
        self::assertIsArray($members);
        self::assertCount(5, $members);
        $body = (string) $response->getBody();
        self::assertStringContainsString('Botty', $body);
        self::assertStringContainsString('Accountbot', $body);
        self::assertStringContainsString('5 members', $body);
    }

    public function testGuildRosterVisibilityGatesAnonymousVisitors(): void
    {
        $settings = $this->settingsService('public');
        $settings->setPlain('armory.guild_visibility', 'signed_in');
        $handler = new GuildViewerHandler(
            $this->resolver,
            $this->characterRepository,
            $this->pages,
            $settings,
        );

        $anonymous = $handler->show($this->getRequest('/armory/guild/77'), $this->response(), 77);
        self::assertSame(401, $anonymous->getStatusCode());

        $current = $this->sessionService->create(42, 'password');
        $signedIn = $handler->show($this->getRequest('/armory/guild/77', $this->sessionCookies($current)), $this->response(), 77);
        self::assertSame(200, $signedIn->getStatusCode());
    }

    public function testGuildViewerUnknownGuild404AndBotOnlyGuildListsItsMember(): void
    {
        $current = $this->sessionService->create(42, 'password');
        $cookies = $this->sessionCookies($current);

        $unknown = $this->guildHandler->show(
            $this->getRequest('/armory/guild/999', $cookies),
            $this->response(),
            999,
        );
        self::assertSame(404, $unknown->getStatusCode());
        self::assertStringContainsString('"error":"guild_not_found"', (string) $unknown->getBody());

        $botOnly = $this->guildHandler->show(
            $this->getRequest('/armory/guild/88', $cookies),
            $this->response(),
            88,
        );
        // A guild whose members are all bots still exists and is listed.
        self::assertSame(200, $botOnly->getStatusCode());
        self::assertSame('armory/guild.twig', $this->lastTemplate);
        $members = $this->lastPageData['members'] ?? null;
        self::assertIsArray($members);
        self::assertSame(['Ghostbot'], array_column($members, 'name'));
    }
}
