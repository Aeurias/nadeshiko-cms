<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\Announcements\AnnouncementRecord;
use App\Announcements\AnnouncementType;
use App\App\Http\AuthPageRenderer;
use App\App\Http\HomeHandler;
use App\App\Http\OnlinePlayerList;
use App\App\Http\StatusHandler;
use App\Characters\CharacterRecord;
use App\Session\CsrfService;
use App\Settings\SettingsEncryption;
use App\Settings\SiteSettingsService;
use App\Tests\App\Support\AdminSettingsFakeSettingsRepository;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class HomeHandlerTest extends TestCase
{
    private string $assetsDir;

    /**
     * @var list<string>
     */
    private array $fixtureFiles = [];

    protected function setUp(): void
    {
        $this->assetsDir = sys_get_temp_dir() . '/nadeshiko-home-assets-' . bin2hex(random_bytes(6));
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

    public function testRendersTheHomeTemplateWithTheRealmStatus(): void
    {
        $templates = [];
        $handler = new HomeHandler($this->renderer($templates), new StatusHandler(null, null));

        $response = $handler->show((new ServerRequestFactory())->createServerRequest('GET', '/'), new Response());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('home.twig', $templates[0]['template']);
        self::assertArrayHasKey('realm', $templates[0]['data']);
        self::assertFalse($templates[0]['data']['realm']['auth_up']);
        self::assertNull($templates[0]['data']['realm']['online_count']);
    }

    public function testRendersWithoutRealmDataWhenNoStatusHandlerIsWired(): void
    {
        $templates = [];
        $handler = new HomeHandler($this->renderer($templates));

        $handler->show((new ServerRequestFactory())->createServerRequest('GET', '/'), new Response());

        self::assertSame('home.twig', $templates[0]['template']);
        self::assertArrayNotHasKey('realm', $templates[0]['data']);
        self::assertArrayNotHasKey('online_players', $templates[0]['data']);
        self::assertArrayNotHasKey('online_limit', $templates[0]['data']);
    }

    public function testRendersOnlinePlayersWithMappedIcons(): void
    {
        $this->fixture('class/1.webp');
        $this->fixture('race/1-0.webp');
        $characters = new HomeFakeCharacterRepository();
        $characters->online = [$this->character(1, 'Thrall', 60, 1, 1, 0)];
        $templates = [];
        $handler = new HomeHandler($this->renderer($templates), null, $characters, new OnlinePlayerList($this->assetsDir));

        $handler->show((new ServerRequestFactory())->createServerRequest('GET', '/'), new Response());

        self::assertSame(OnlinePlayerList::PAGE_SIZE, $characters->lastLimit);
        self::assertSame(0, $characters->lastOffset);
        self::assertSame(48, $templates[0]['data']['online_limit']);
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
        self::assertSame(
            [
                'alliance' => 1,
                'horde' => 0,
                'classes' => [['class_id' => 1, 'name' => 'Warrior', 'count' => 1]],
            ],
            $templates[0]['data']['online_summary'],
        );
    }

    public function testFallsBackToTheNeutralGenderRaceIconAndClampsUnknownGenders(): void
    {
        $this->fixture('race/7-0.webp');
        $characters = new HomeFakeCharacterRepository();
        $characters->online = [
            $this->character(1, 'Female', 10, 1, 7, 1),
            $this->character(2, 'Odd', 10, 1, 7, 5),
        ];
        $templates = [];
        $handler = new HomeHandler($this->renderer($templates), null, $characters, new OnlinePlayerList($this->assetsDir));

        $handler->show((new ServerRequestFactory())->createServerRequest('GET', '/'), new Response());

        $players = $templates[0]['data']['online_players'];
        self::assertIsArray($players);
        self::assertSame(
            ['/assets/img/wow/race/7-0.webp', '/assets/img/wow/race/7-0.webp'],
            array_map(static fn (array $player): mixed => $player['race_icon'], $players),
        );
    }

    public function testSetsIconsToNullWhenTheBundledArtIsMissing(): void
    {
        $characters = new HomeFakeCharacterRepository();
        $characters->online = [$this->character(1, 'Unknown', 1, 99, 99, 1)];
        $templates = [];
        $handler = new HomeHandler($this->renderer($templates), null, $characters, new OnlinePlayerList($this->assetsDir));

        $handler->show((new ServerRequestFactory())->createServerRequest('GET', '/'), new Response());

        $players = $templates[0]['data']['online_players'];
        self::assertIsArray($players);
        self::assertIsArray($players[0]);
        self::assertNull($players[0]['class_icon']);
        self::assertNull($players[0]['race_icon']);
    }

    public function testKeepsTheRealmStatusWhenTheOnlineLookupFails(): void
    {
        $characters = new HomeFakeCharacterRepository();
        $characters->fail = true;
        $templates = [];
        $handler = new HomeHandler(
            $this->renderer($templates),
            new StatusHandler(null, null),
            $characters,
            new OnlinePlayerList($this->assetsDir),
        );

        $handler->show((new ServerRequestFactory())->createServerRequest('GET', '/'), new Response());

        self::assertArrayHasKey('realm', $templates[0]['data']);
        self::assertArrayNotHasKey('online_players', $templates[0]['data']);
        self::assertArrayNotHasKey('online_limit', $templates[0]['data']);
    }

    public function testRendersTheLatestAnnouncementsAsAChangelog(): void
    {
        $announcements = new HomeFakeAnnouncementRepository();
        $announcements->published = [
            $this->announcement(1, 'double-xp-weekend', 'Double XP weekend', 'Double experience runs all weekend on every realm.'),
            $this->announcement(2, 'new-dungeon', 'New dungeon opens', str_repeat('Long body text. ', 40)),
        ];
        $templates = [];
        $handler = new HomeHandler(
            $this->renderer($templates),
            null,
            null,
            new OnlinePlayerList($this->assetsDir),
            $announcements,
        );

        $handler->show((new ServerRequestFactory())->createServerRequest('GET', '/'), new Response());

        self::assertSame(3, $announcements->lastLimit);
        $entries = $templates[0]['data']['announcements'];
        self::assertIsArray($entries);
        self::assertSame('double-xp-weekend', $entries[0]['slug']);
        self::assertSame('Double XP weekend', $entries[0]['title']);
        self::assertSame('Changelog', $entries[0]['type']);
        self::assertSame('3 December 2026', $entries[0]['published_at']);
        self::assertSame('Double experience runs all weekend on every realm.', $entries[0]['excerpt']);
        self::assertSame(221, mb_strlen($entries[1]['excerpt']));
    }

    public function testPassesWhetherTheAnnouncementsPageIsEnabled(): void
    {
        $announcements = new HomeFakeAnnouncementRepository();
        $announcements->published = [
            $this->announcement(1, 'double-xp-weekend', 'Double XP weekend', 'Double experience runs all weekend.'),
        ];
        $repository = new AdminSettingsFakeSettingsRepository();
        $repository->put('pages.announcements_enabled', '0', false, new DateTimeImmutable('2026-12-03 12:00:00'));
        $settings = new SiteSettingsService(
            $repository,
            new SettingsEncryption(static fn (): string => 'home-handler-test-key-0123456789abcdef'),
        );
        $templates = [];
        $handler = new HomeHandler(
            $this->renderer($templates),
            null,
            null,
            new OnlinePlayerList($this->assetsDir),
            $announcements,
            $settings,
        );

        $handler->show((new ServerRequestFactory())->createServerRequest('GET', '/'), new Response());

        self::assertFalse($templates[0]['data']['announcements_enabled'] ?? null);
    }

    public function testPassesTheHomeChangelogDisplayMode(): void
    {
        $announcements = new HomeFakeAnnouncementRepository();
        $announcements->published = [
            $this->announcement(1, 'double-xp-weekend', 'Double XP weekend', 'Double experience runs all weekend.'),
        ];
        $repository = new AdminSettingsFakeSettingsRepository();
        $repository->put('home.changelog_display', 'title', false, new DateTimeImmutable('2026-12-03 12:00:00'));
        $settings = new SiteSettingsService(
            $repository,
            new SettingsEncryption(static fn (): string => 'home-handler-test-key-0123456789abcdef'),
        );
        $templates = [];
        $handler = new HomeHandler(
            $this->renderer($templates),
            null,
            null,
            new OnlinePlayerList($this->assetsDir),
            $announcements,
            $settings,
        );

        $handler->show((new ServerRequestFactory())->createServerRequest('GET', '/'), new Response());

        self::assertSame('title', $templates[0]['data']['changelog_display'] ?? null);
        self::assertArrayHasKey('announcements', $templates[0]['data']);
        self::assertSame(3, $announcements->lastLimit);
    }

    public function testHiddenHomeChangelogSkipsTheAnnouncementLookup(): void
    {
        $announcements = new HomeFakeAnnouncementRepository();
        $announcements->published = [
            $this->announcement(1, 'double-xp-weekend', 'Double XP weekend', 'Double experience runs all weekend.'),
        ];
        $repository = new AdminSettingsFakeSettingsRepository();
        $repository->put('home.changelog_display', 'hidden', false, new DateTimeImmutable('2026-12-03 12:00:00'));
        $settings = new SiteSettingsService(
            $repository,
            new SettingsEncryption(static fn (): string => 'home-handler-test-key-0123456789abcdef'),
        );
        $templates = [];
        $handler = new HomeHandler(
            $this->renderer($templates),
            null,
            null,
            new OnlinePlayerList($this->assetsDir),
            $announcements,
            $settings,
        );

        $handler->show((new ServerRequestFactory())->createServerRequest('GET', '/'), new Response());

        self::assertSame('hidden', $templates[0]['data']['changelog_display'] ?? null);
        self::assertArrayNotHasKey('announcements', $templates[0]['data']);
        self::assertSame(0, $announcements->lastLimit);
    }

    public function testUnknownHomeChangelogDisplayFallsBackToFull(): void
    {
        $announcements = new HomeFakeAnnouncementRepository();
        $announcements->published = [
            $this->announcement(1, 'double-xp-weekend', 'Double XP weekend', 'Double experience runs all weekend.'),
        ];
        $repository = new AdminSettingsFakeSettingsRepository();
        $repository->put('home.changelog_display', 'compact', false, new DateTimeImmutable('2026-12-03 12:00:00'));
        $settings = new SiteSettingsService(
            $repository,
            new SettingsEncryption(static fn (): string => 'home-handler-test-key-0123456789abcdef'),
        );
        $templates = [];
        $handler = new HomeHandler(
            $this->renderer($templates),
            null,
            null,
            new OnlinePlayerList($this->assetsDir),
            $announcements,
            $settings,
        );

        $handler->show((new ServerRequestFactory())->createServerRequest('GET', '/'), new Response());

        self::assertSame('full', $templates[0]['data']['changelog_display'] ?? null);
    }

    public function testOmitsTheChangelogWhenTheAnnouncementLookupFails(): void
    {
        $announcements = new HomeFakeAnnouncementRepository();
        $announcements->fail = true;
        $templates = [];
        $handler = new HomeHandler(
            $this->renderer($templates),
            new StatusHandler(null, null),
            null,
            new OnlinePlayerList($this->assetsDir),
            $announcements,
        );

        $handler->show((new ServerRequestFactory())->createServerRequest('GET', '/'), new Response());

        self::assertArrayHasKey('realm', $templates[0]['data']);
        self::assertArrayNotHasKey('announcements', $templates[0]['data']);
    }

    private function announcement(int $id, string $slug, string $title, string $body): AnnouncementRecord
    {
        return new AnnouncementRecord(
            id: $id,
            slug: $slug,
            title: $title,
            body: $body,
            type: AnnouncementType::Changelog,
            publishedAt: new DateTimeImmutable('2026-12-03 12:00:00'),
            createdBy: 1,
            createdAt: new DateTimeImmutable('2026-12-02 12:00:00'),
            updatedAt: new DateTimeImmutable('2026-12-02 12:00:00'),
        );
    }

    private function character(
        int $guid,
        string $name,
        int $level,
        int $classId,
        int $raceId,
        int $gender,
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
