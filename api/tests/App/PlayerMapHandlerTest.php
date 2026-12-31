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
 * The map page is a shell with per-layer counts; marker tuples come
 * from the data endpoint, grouped per layer, with instance players
 * listed separately.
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
        self::assertSame(2, $layers[0]['count']);
        self::assertSame(0, $layers[1]['count']);
        self::assertSame(0, $layers[2]['count']);
        self::assertArrayNotHasKey('markers', $layers[0]);

        self::assertCount(1, $data['instances']);
        self::assertSame('Dungeon Crawler', $data['instances'][0]['name']);
    }

    public function testDataEndpointReturnsUnclusteredTuplesPerLayer(): void
    {
        $characters = new HomeFakeCharacterRepository();
        $characters->online = [
            $this->character(1, 'First', 0, 1000.0, 1000.0, 1519),
            $this->character(2, 'Second', 0, 1010.0, 1000.0, 1519),
            $this->character(3, 'Dungeon Crawler', 33, 100.0, 100.0, 3456),
        ];
        $templates = [];
        $handler = new PlayerMapHandler($this->renderer($templates), $characters, new OnlinePlayerList($this->assetsDir), settings: $this->publicMapSettings());

        $payload = $this->dataPayload($handler);

        self::assertTrue($payload['link_characters']);
        self::assertSame(3, $payload['online_total']);
        self::assertCount(2, $payload['layers'][0]['players']);
        self::assertSame(2, $payload['layers'][0]['count']);

        $first = $payload['layers'][0]['players'][0];
        self::assertSame(1, $first[0]);
        self::assertSame('First', $first[6]);
        self::assertSame(80, $first[5]);
        self::assertSame(0, $first[3]);
        self::assertSame(['Human'], $payload['dicts']['races']);
        self::assertSame(['Warrior'], $payload['dicts']['classes']);
        self::assertCount(1, $payload['dicts']['zones']);
        self::assertSame($payload['dicts']['zones'][0], 'Zone #1519');

        self::assertCount(1, $payload['instances']);
        self::assertSame('Dungeon Crawler', $payload['instances'][0]['name']);
    }

    public function testDataEndpointHidesIdentitiesWhileTheArmoryIsGated(): void
    {
        $settings = $this->publicMapSettings();
        $settings->setPlain('armory.visibility', 'signed_in');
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

        $settings->setPlain('bots.hide_map', '0');
        $payload = $this->dataPayload($handler);

        self::assertFalse($payload['link_characters']);
        self::assertCount(2, $payload['layers'][0]['players']);
        foreach ($payload['layers'][0]['players'] as $tuple) {
            self::assertSame(0, $tuple[0]);
            self::assertSame(0, $tuple[5]);
            self::assertNotSame('Stormwind Hero', $tuple[6]);
            self::assertNotSame('Dungeon Bot', $tuple[6]);
        }
        self::assertSame(0, $payload['layers'][0]['players'][0][4]);
        self::assertSame(0, $payload['layers'][0]['players'][1][4]);
        self::assertSame([''], $payload['dicts']['zones']);
    }

    public function testDataEndpointRequiresSignInWhileTheMapIsGated(): void
    {
        $repository = new AdminSettingsFakeSettingsRepository();
        $settings = new SiteSettingsService(
            $repository,
            new SettingsEncryption(static fn (): string => str_repeat('k', 32)),
        );
        $templates = [];
        $handler = new PlayerMapHandler($this->renderer($templates), settings: $settings);

        $response = $handler->data((new ServerRequestFactory())->createServerRequest('GET', '/map/data.json'), new Response());

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('private, no-store', $response->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('authentication_required', (string) $response->getBody());
    }

    public function testDataEndpointReturnsEmptyLayersWhenOnlinePlayersAreHidden(): void
    {
        $settings = $this->publicMapSettings();
        $settings->setPlain('realm.show_online_count', '0');
        $characters = new HomeFakeCharacterRepository();
        $characters->online = [
            $this->character(1, 'Stormwind Hero', 0, -8913.2, 554.6, 1519),
        ];
        $templates = [];
        $handler = new PlayerMapHandler(
            $this->renderer($templates),
            $characters,
            new OnlinePlayerList($this->assetsDir),
            settings: $settings,
        );

        $payload = $this->dataPayload($handler);

        self::assertSame(0, $payload['online_total']);
        self::assertCount(3, $payload['layers']);
        foreach ($payload['layers'] as $layer) {
            self::assertSame(0, $layer['count']);
            self::assertSame([], $layer['players']);
        }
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

        $payload = $this->dataPayload($handler);
        self::assertCount(1, $payload['layers'][0]['players']);
        self::assertSame('Stormwind Hero', $payload['layers'][0]['players'][0][6]);

        $settings->setPlain('bots.hide_map', '0');
        $payload = $this->dataPayload($handler);

        self::assertCount(2, $payload['layers'][0]['players']);
        $botTuple = $payload['layers'][0]['players'][1];
        self::assertSame('Dungeon Bot', $botTuple[6]);
        self::assertSame(1, $botTuple[4]);
        self::assertFalse($payload['link_bots']);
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

        $payload = $this->dataPayload($handler);

        self::assertSame(250, $payload['online_total']);
        $names = array_column($payload['layers'][0]['players'], 6);
        self::assertContains('Char250', $names);
    }

    public function testPageShellCountsEveryOnlinePlayerWithoutMarkerRows(): void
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

        $response = $handler->show((new ServerRequestFactory())->createServerRequest('GET', '/map'), new Response());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(250, $templates[0]['data']['online_total']);
        self::assertSame(250, $templates[0]['data']['online_limit']);
        self::assertSame(250, $templates[0]['data']['layers'][0]['count']);
        self::assertArrayNotHasKey('markers', $templates[0]['data']['layers'][0]);
        self::assertArrayNotHasKey('players', $templates[0]['data']['layers'][0]);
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
        self::assertCount(3, $templates[0]['data']['layers']);
    }

    /**
     * @return array<string, mixed>
     */
    private function dataPayload(PlayerMapHandler $handler): array
    {
        $response = $handler->data((new ServerRequestFactory())->createServerRequest('GET', '/map/data.json'), new Response());
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('private, no-store', $response->getHeaderLine('Cache-Control'));

        $decoded = json_decode((string) $response->getBody(), true);
        self::assertIsArray($decoded);

        return $decoded;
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
