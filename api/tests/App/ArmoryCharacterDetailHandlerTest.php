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

final class ArmoryCharacterDetailHandlerTest extends ArmoryHandlersTestCase
{
    public function testCharacterDetailShowsMappedFieldsAndFullGuildCount(): void
    {
        $current = $this->sessionService->create(42, 'password');

        $response = $this->detailHandler->show(
            $this->getRequest('/armory/character/501', $this->sessionCookies($current)),
            $this->response(),
            501,
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('armory/character.twig', $this->lastTemplate);
        self::assertSame(501, $this->characterRepository->lastFindByGuid);
        self::assertSame(77, $this->characterRepository->lastGuildRosterId);

        $character = $this->lastPageData['character'] ?? null;
        self::assertIsArray($character);
        self::assertSame(501, $character['guid'] ?? null);
        self::assertSame('Arthas', $character['name'] ?? null);
        self::assertSame(80, $character['level'] ?? null);
        self::assertSame('Death Knight', $character['class_name'] ?? null);
        self::assertSame('Human', $character['race_name'] ?? null);
        self::assertSame('Male', $character['gender_label'] ?? null);
        self::assertTrue($character['online'] ?? null);
        self::assertSame(2, $character['total_time_hours'] ?? null);

        // Every guild member counts, bots included: the count
        // matches the roster page.
        self::assertSame(['id' => 77, 'member_count' => 5], $this->lastPageData['guild'] ?? null);

        self::assertSame(501, $this->characterRepository->lastAchievementsGuid);
        self::assertSame(50, $this->characterRepository->lastAchievementsLimit);
        self::assertSame([
            ['achievement' => 6, 'created_at' => '2023-11-14 22:13:20 UTC'],
            ['achievement' => 123, 'created_at' => '2026-12-01 10:11:12 UTC'],
        ], $this->lastPageData['achievements'] ?? null);

        $body = (string) $response->getBody();
        self::assertStringContainsString('2023-11-14 22:13:20 UTC', $body);
        self::assertStringContainsString('2026-12-01 10:11:12 UTC', $body);
        self::assertStringContainsString('Arthas', $body);
        self::assertStringContainsString('Death Knight', $body);
        self::assertStringContainsString('Human', $body);
        self::assertStringContainsString('Male', $body);
        self::assertStringContainsString('2 hours', $body);
        self::assertStringContainsString('/armory/guild/77', $body);
        self::assertStringContainsString('Guild #77', $body);
        self::assertStringContainsString('5 members', $body);
        self::assertStringNotContainsString('Botty', $body);
        self::assertStringNotContainsString('Accountbot', $body);
    }

    public function testCharacterDetailWithoutGuildShowsNoGuildMessage(): void
    {
        $current = $this->sessionService->create(42, 'password');

        $response = $this->detailHandler->show(
            $this->getRequest('/armory/character/506', $this->sessionCookies($current)),
            $this->response(),
            506,
        );

        self::assertSame(200, $response->getStatusCode());

        $character = $this->lastPageData['character'] ?? null;
        self::assertIsArray($character);
        self::assertSame('Female', $character['gender_label'] ?? null);
        self::assertSame(1, $character['total_time_hours'] ?? null);
        self::assertNull($this->lastPageData['guild'] ?? null);

        $body = (string) $response->getBody();
        self::assertStringContainsString('Female', $body);
        self::assertStringContainsString('1 hour', $body);
        self::assertStringContainsString('This character is not in a guild.', $body);
        self::assertStringNotContainsString('/armory/guild/', $body);
    }

    public function testCharacterDetailMissingAndBotExcludedAnswerTheSame404(): void
    {
        $current = $this->sessionService->create(42, 'password');
        $cookies = $this->sessionCookies($current);

        $missing = $this->detailHandler->show(
            $this->getRequest('/armory/character/9999', $cookies),
            $this->response(),
            9999,
        );
        self::assertSame(404, $missing->getStatusCode());
        self::assertStringContainsString('"error":"character_not_found"', (string) $missing->getBody());

        $botByGuid = $this->detailHandler->show(
            $this->getRequest('/armory/character/504', $cookies),
            $this->response(),
            504,
        );
        self::assertSame(404, $botByGuid->getStatusCode());
        self::assertSame((string) $missing->getBody(), (string) $botByGuid->getBody());

        $botByAccount = $this->detailHandler->show(
            $this->getRequest('/armory/character/505', $cookies),
            $this->response(),
            505,
        );
        self::assertSame(404, $botByAccount->getStatusCode());
        self::assertSame((string) $missing->getBody(), (string) $botByAccount->getBody());

        self::assertNull($this->characterRepository->lastGuildRosterId);
        self::assertSame('', $this->lastTemplate);
    }

    public function testCharacterDetailWithNullBotServiceDoesNotHideBots(): void
    {
        $current = $this->sessionService->create(42, 'password');
        $handler = new CharacterDetailHandler(
            $this->resolver,
            $this->characterRepository,
            null,
            $this->pages,
        );

        $response = $handler->show(
            $this->getRequest('/armory/character/504', $this->sessionCookies($current)),
            $this->response(),
            504,
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Botty', (string) $response->getBody());
    }
}
