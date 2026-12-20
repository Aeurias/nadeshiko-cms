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

final class ArmoryTemplatesTest extends ArmoryHandlersTestCase
{
    public function testArmoryTemplatesEscapeHostileValues(): void
    {
        $view = Twig::create($this->templatesPath(), [
            'cache' => false,
            'autoescape' => 'html',
        ]);

        $character = $view->render($this->response(), 'armory/character.twig', [
            'character' => [
                'guid' => 501,
                'name' => '<script>alert("xss")</script>',
                'level' => 80,
                'class_name' => '"><img src=x onerror=alert(1)>',
                'race_name' => 'Human',
                'gender_label' => 'Male',
                'online' => true,
                'total_time_hours' => 2,
            ],
            'guild' => null,
            'achievements' => [
                [
                    'achievement' => 6,
                    'created_at' => '<script>alert("ach")</script>',
                ],
            ],
        ]);
        $characterBody = (string) $character->getBody();
        self::assertStringContainsString('&lt;script&gt;', $characterBody);
        self::assertStringNotContainsString('<script>alert', $characterBody);
        self::assertStringNotContainsString('<img src=x', $characterBody);

        $guild = $view->render($this->response(), 'armory/guild.twig', [
            'guild_id' => 77,
            'members' => [
                [
                    'guid' => 501,
                    'name' => '<script>alert("guild")</script>',
                    'level' => 80,
                    'class_name' => 'Mage',
                    'race_name' => '"><svg onload=alert(2)>',
                    'online' => true,
                    'guild_rank' => 1,
                ],
                [
                    'guid' => 502,
                    'name' => 'Jaina',
                    'level' => 79,
                    'class_name' => 'Mage',
                    'race_name' => 'Blood Elf',
                    'online' => false,
                ],
            ],
        ]);
        $guildBody = (string) $guild->getBody();
        self::assertStringContainsString('Rank 1', $guildBody);
        self::assertStringContainsString('—', $guildBody);
        self::assertStringContainsString('&lt;script&gt;', $guildBody);
        self::assertStringNotContainsString('<script>alert', $guildBody);
        self::assertStringNotContainsString('<svg onload', $guildBody);
        self::assertStringContainsString('Guild #77', $guildBody);

        $search = $view->render($this->response(), 'armory/search.twig', [
            'query' => '"><script>alert(3)</script>',
            'error' => null,
            'result_character' => [
                'guid' => 502,
                'name' => '<b>Jaina</b>',
                'level' => 79,
                'class_name' => 'Mage',
                'race_name' => 'Blood Elf',
                'online' => false,
            ],
        ]);
        $searchBody = (string) $search->getBody();
        self::assertStringContainsString('&lt;script&gt;', $searchBody);
        self::assertStringNotContainsString('<script>alert', $searchBody);
        self::assertStringNotContainsString('<b>Jaina</b>', $searchBody);
    }
}
