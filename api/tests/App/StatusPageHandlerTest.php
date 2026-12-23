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
use App\App\Http\StatusHandler;
use App\App\Http\StatusPageHandler;
use App\Characters\BotExclusionService;
use App\Characters\CharacterRecord;
use App\Session\CsrfService;
use App\Settings\SettingsEncryption;
use App\Settings\SiteSettingsService;
use App\Tests\App\Support\AdminSettingsFakeSettingsRepository;
use App\Tests\App\Support\ArmoryFakeBotExclusionRepository;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class StatusPageHandlerTest extends TestCase
{
    private string $assetsDir;

    /**
     * @var list<string>
     */
    private array $fixtureFiles = [];

    protected function setUp(): void
    {
        $this->assetsDir = sys_get_temp_dir() . '/nadeshiko-status-page-assets-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach ($this->fixtureFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        $directories = [
            $this->assetsDir . '/assets/img/wow/class',
            $this->assetsDir . '/assets/img/wow/race',
            $this->assetsDir . '/assets/img/wow',
            $this->assetsDir . '/assets/img',
            $this->assetsDir . '/assets',
            $this->assetsDir,
        ];
        foreach ($directories as $directory) {
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
    }

    public function testRendersTheStatusTemplateWithTheRealmStatus(): void
    {
        $templates = [];
        $handler = new StatusPageHandler($this->renderer($templates), new StatusHandler(null, null));

        $response = $handler->show(
            (new ServerRequestFactory())->createServerRequest('GET', '/status'),
            new Response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('status.twig', $templates[0]['template']);
        self::assertArrayHasKey('realm', $templates[0]['data']);
        self::assertFalse($templates[0]['data']['realm']['auth_up']);
        self::assertNull($templates[0]['data']['realm']['online_count']);
    }

    public function testOmitsTheRealmSectionWhenTheStatusLookupFails(): void
    {
        // Skipping the constructor leaves the service uninitialised, so
        // realmStatus() throws like a failed status dependency.
        $status = (new ReflectionClass(StatusHandler::class))->newInstanceWithoutConstructor();
        $templates = [];
        $handler = new StatusPageHandler($this->renderer($templates), $status);

        $handler->show((new ServerRequestFactory())->createServerRequest('GET', '/status'), new Response());

        self::assertSame('status.twig', $templates[0]['template']);
        self::assertArrayNotHasKey('realm', $templates[0]['data']);
    }

    public function testRendersOnlinePlayersWithMappedIcons(): void
    {
        $this->fixture('class/1.webp');
        $this->fixture('race/1-0.webp');
        $characters = new HomeFakeCharacterRepository();
        $characters->online = [$this->character(1, 'Thrall', 60, 1, 1, 0)];
        $templates = [];
        $handler = new StatusPageHandler(
            $this->renderer($templates),
            null,
            $characters,
            new OnlinePlayerList($this->assetsDir),
        );

        $handler->show((new ServerRequestFactory())->createServerRequest('GET', '/status'), new Response());

        self::assertSame(OnlinePlayerList::PAGE_SIZE, $characters->lastLimit);
        self::assertSame(0, $characters->lastOffset);
        self::assertSame(OnlinePlayerList::ONLINE_LIMIT, $templates[0]['data']['online_limit']);
        self::assertSame(
            [[
                'guid' => 1,
                'name' => 'Thrall',
                'level' => 60,
                'class_id' => 1,
                'class_name' => 'Warrior',
                'race_id' => 1,
                'race_name' => 'Human',
                'gender' => 0,
                'faction' => 'alliance',
                'zone_id' => null,
                'zone_name' => null,
                'map_id' => null,
                'x' => null,
                'y' => null,
                'class_icon' => '/assets/img/wow/class/1.webp',
                'race_icon' => '/assets/img/wow/race/1-0.webp',
                'is_bot' => false,
            ]],
            $templates[0]['data']['online_players'],
        );
    }

    public function testStatusMapFollowsTheMapSurfaceNotTheOnlineList(): void
    {
        $settings = new SiteSettingsService(
            new AdminSettingsFakeSettingsRepository(),
            new SettingsEncryption(static fn (): string => 'status-map-test-key-0123456789abc'),
        );
        $settings->setPlain('map.show_on_status', '1');
        $settings->setPlain('map.visibility', 'public');
        $settings->setPlain('armory.visibility', 'public');
        // Online keeps the default hide; the map is told to show.
        $settings->setPlain('bots.hide_map', '0');

        $botRepository = new ArmoryFakeBotExclusionRepository();
        $botRepository->excludedGuids = [2];
        $characters = new HomeFakeCharacterRepository();
        $characters->online = [
            $this->character(1, 'Thrall', 60, 1, 1, 0, 0, -8913.2, 554.6),
            $this->character(2, 'Botty', 10, 1, 1, 0, 0, 1629.4, -4373.4),
        ];
        $templates = [];
        $handler = new StatusPageHandler(
            $this->renderer($templates),
            null,
            $characters,
            new OnlinePlayerList($this->assetsDir, new BotExclusionService($botRepository, $settings)),
            $settings,
        );

        $handler->show((new ServerRequestFactory())->createServerRequest('GET', '/status'), new Response());

        $data = $templates[0]['data'];
        self::assertSame(['Thrall'], array_column($data['online_players'], 'name'));
        $markerNames = [];
        foreach ($data['map']['layers'] as $layer) {
            foreach ($layer['markers'] as $marker) {
                $markerNames = [...$markerNames, ...$marker['names']];
            }
        }
        sort($markerNames);
        self::assertSame(['Botty', 'Thrall'], $markerNames);
    }

    public function testKeepsTheRealmStatusWhenTheOnlineLookupFails(): void
    {
        $characters = new HomeFakeCharacterRepository();
        $characters->fail = true;
        $templates = [];
        $handler = new StatusPageHandler(
            $this->renderer($templates),
            new StatusHandler(null, null),
            $characters,
            new OnlinePlayerList($this->assetsDir),
        );

        $handler->show((new ServerRequestFactory())->createServerRequest('GET', '/status'), new Response());

        self::assertArrayHasKey('realm', $templates[0]['data']);
        self::assertArrayNotHasKey('online_players', $templates[0]['data']);
        self::assertArrayNotHasKey('online_limit', $templates[0]['data']);
    }

    public function testRendersWithoutOptionalDataWhenNothingIsWired(): void
    {
        $templates = [];
        $handler = new StatusPageHandler($this->renderer($templates));

        $handler->show((new ServerRequestFactory())->createServerRequest('GET', '/status'), new Response());

        self::assertSame('status.twig', $templates[0]['template']);
        self::assertArrayNotHasKey('realm', $templates[0]['data']);
        self::assertArrayNotHasKey('online_players', $templates[0]['data']);
        self::assertArrayNotHasKey('online_limit', $templates[0]['data']);
    }

    private function character(
        int $guid,
        string $name,
        int $level,
        int $classId,
        int $raceId,
        int $gender,
        ?int $mapId = null,
        ?float $x = null,
        ?float $y = null,
    ): CharacterRecord {
        return new CharacterRecord(
            guid: $guid,
            accountId: 1,
            name: $name,
            level: $level,
            classId: $classId,
            raceId: $raceId,
            gender: $gender,
            guildId: null,
            online: true,
            totalTimeSeconds: 0,
            mapId: $mapId,
            positionX: $x,
            positionY: $y,
        );
    }

    private function fixture(string $relativePath): void
    {
        $path = $this->assetsDir . '/assets/img/wow/' . $relativePath;
        $directory = dirname($path);
        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        touch($path);
        $this->fixtureFiles[] = $path;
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
