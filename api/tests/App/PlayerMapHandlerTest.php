<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Http\AuthPageRenderer;
use App\App\Http\OnlinePlayerList;
use App\App\Http\PlayerMapHandler;
use App\Characters\BotExclusionService;
use App\Characters\CharacterRecord;
use App\Settings\SettingsEncryption;
use App\Settings\SiteSettingsService;
use App\Tests\App\Support\AdminSettingsFakeSettingsRepository;
use App\Tests\App\Support\ArmoryFakeBotExclusionRepository;
use App\Session\CsrfService;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * The map page reads the online list once, groups markers per layer
 * and lists instance players separately.
 */
final class PlayerMapHandlerTest extends TestCase
{
    private string $assetsDir;

    protected function setUp(): void
    {
        $this->assetsDir = sys_get_temp_dir() . '/map-test-assets-' . bin2hex(random_bytes(4));
        mkdir($this->assetsDir, 0777, true);
    }

    protected function tearDown(): void
    {
        @rmdir($this->assetsDir);
    }

    public function testGroupsMarkersByLayerAndListsInstances(): void
    {
        $characters = new HomeFakeCharacterRepository();
        $characters->online = [
            $this->character(1, 'Stormwind Hero', 0, -8913.2, 554.6, 1519),
            $this->character(2, 'Durotar Grunt', 1, 1629.4, -4373.4, 1637, 2),
            $this->character(3, 'Dungeon Crawler', 33, 100.0, 100.0, 3456),
        ];
        $templates = [];
        $handler = new PlayerMapHandler(
            $this->renderer($templates),
            $characters,
            new OnlinePlayerList($this->assetsDir),
            $this->publicMapSettings(),
        );

        $response = $handler->show((new ServerRequestFactory())->createServerRequest('GET', '/map'), new Response());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('map.twig', $templates[0]['template']);
        $data = $templates[0]['data'];
        self::assertSame(3, $data['online_total']);

        $layers = $data['layers'];
        self::assertCount(3, $layers);
        self::assertCount(2, $layers[0]['markers']);
        self::assertSame(['Stormwind Hero'], $layers[0]['markers'][0]['names']);
        self::assertSame(1, $layers[0]['markers'][0]['alliance']);
        self::assertSame(['Durotar Grunt'], $layers[0]['markers'][1]['names']);
        self::assertSame(1, $layers[0]['markers'][1]['horde']);
        self::assertSame([], $layers[1]['markers']);
        self::assertSame([], $layers[2]['markers']);

        self::assertCount(1, $data['instances']);
        self::assertSame('Dungeon Crawler', $data['instances'][0]['name']);
    }

    public function testNearbyMarkersCluster(): void
    {
        $characters = new HomeFakeCharacterRepository();
        $characters->online = [
            $this->character(1, 'First', 0, 1000.0, 1000.0, 1519),
            $this->character(2, 'Second', 0, 1010.0, 1000.0, 1519),
        ];
        $templates = [];
        $handler = new PlayerMapHandler($this->renderer($templates), $characters, new OnlinePlayerList($this->assetsDir), settings: $this->publicMapSettings());

        $handler->show((new ServerRequestFactory())->createServerRequest('GET', '/map'), new Response());

        $markers = $templates[0]['data']['layers'][0]['markers'];
        self::assertCount(1, $markers);
        self::assertSame(['First', 'Second'], $markers[0]['names']);
    }

    public function testMapSurfaceHidesListedBotsUnlessShown(): void
    {
        $settings = $this->publicMapSettings();
        $botRepository = new ArmoryFakeBotExclusionRepository();
        $botRepository->excludedGuids = [2];
        $characters = new HomeFakeCharacterRepository();
        $characters->online = [
            $this->character(1, 'Stormwind Hero', 0, -8913.2, 554.6, 1519),
            $this->character(2, 'Dungeon Bot', 0, 1629.4, -4373.4, 1637, 2),
        ];
        $templates = [];
        $handler = new PlayerMapHandler(
            $this->renderer($templates),
            $characters,
            new OnlinePlayerList($this->assetsDir, new BotExclusionService($botRepository, $settings)),
            settings: $settings,
        );
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/map');

        $handler->show($request, new Response());

        $markers = $templates[0]['data']['layers'][0]['markers'];
        self::assertSame([['Stormwind Hero']], array_column($markers, 'names'));

        $settings->setPlain('bots.hide_map', '0');
        $handler->show($request, new Response());

        $markers = $templates[1]['data']['layers'][0]['markers'];
        self::assertCount(2, $markers);
        $botMarker = $markers[1];
        self::assertSame(['Dungeon Bot'], $botMarker['names']);
        self::assertSame(1, $botMarker['bots']);
        self::assertTrue($botMarker['players'][0]['is_bot']);
        self::assertFalse($templates[1]['data']['link_bots']);
    }

    public function testMapsShowEveryOnlinePlayerBeyondOnePage(): void
    {
        $characters = new HomeFakeCharacterRepository();
        for ($guid = 1; $guid <= 250; $guid++) {
            $characters->online[] = $this->character($guid, 'Char' . $guid, 0, 1000.0 + $guid, 1000.0, 1519);
        }
        $templates = [];
        $handler = new PlayerMapHandler(
            $this->renderer($templates),
            $characters,
            new OnlinePlayerList($this->assetsDir),
            settings: $this->publicMapSettings(),
        );

        $handler->show((new ServerRequestFactory())->createServerRequest('GET', '/map'), new Response());

        self::assertSame(250, $templates[0]['data']['online_total']);
        $names = [];
        foreach ($templates[0]['data']['layers'][0]['markers'] as $marker) {
            $names = array_merge($names, $marker['names']);
        }
        self::assertContains('Char250', $names);
    }

    public function testFailsSoftWhenTheLookupThrows(): void
    {
        $characters = new HomeFakeCharacterRepository();
        $characters->fail = true;
        $templates = [];
        $handler = new PlayerMapHandler($this->renderer($templates), $characters, new OnlinePlayerList($this->assetsDir), settings: $this->publicMapSettings());

        $response = $handler->show((new ServerRequestFactory())->createServerRequest('GET', '/map'), new Response());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(0, $templates[0]['data']['online_total']);
    }

    public function testRendersWithoutARepository(): void
    {
        $templates = [];
        $handler = new PlayerMapHandler($this->renderer($templates), settings: $this->publicMapSettings());

        $handler->show((new ServerRequestFactory())->createServerRequest('GET', '/map'), new Response());

        self::assertSame(0, $templates[0]['data']['online_total']);
    }

    private function character(int $guid, string $name, int $mapId, float $x, float $y, int $zoneId, int $raceId = 1): CharacterRecord
    {
        return new CharacterRecord(
            guid: $guid,
            accountId: 1,
            name: $name,
            level: 80,
            classId: 1,
            raceId: $raceId,
            gender: 0,
            guildId: null,
            online: true,
            totalTimeSeconds: 0,
            zoneId: $zoneId,
            mapId: $mapId,
            positionX: $x,
            positionY: $y,
        );
    }

    private function publicMapSettings(): SiteSettingsService
    {
        $repository = new AdminSettingsFakeSettingsRepository();
        $settings = new SiteSettingsService(
            $repository,
            new SettingsEncryption(static fn (): string => str_repeat('k', 32)),
        );
        $settings->setPlain('map.visibility', 'public');
        $settings->setPlain('armory.visibility', 'public');

        return $settings;
    }

    /**
     * @param list<array{template: string, data: array<string, mixed>}> $templates
     */
    private function renderer(array &$templates): AuthPageRenderer
    {
        return new AuthPageRenderer(
            new CsrfService(static fn (): string => 'test-app-key'),
            static function (string $template, array $data) use (&$templates): string {
                $templates[] = ['template' => $template, 'data' => $data];

                return '<html><body>' . $template . '</body></html>';
            },
        );
    }
}
