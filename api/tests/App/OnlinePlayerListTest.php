<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Http\OnlinePlayerList;
use App\Characters\BotExclusionService;
use App\Characters\CharacterRecord;
use App\Settings\SettingsEncryption;
use App\Settings\SiteSettingsService;
use App\Tests\App\Support\AdminSettingsFakeSettingsRepository;
use App\Tests\App\Support\ArmoryFakeBotExclusionRepository;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The online list filters and marks bots per surface, driven by
 * the Player bots settings tab.
 */
final class OnlinePlayerListTest extends TestCase
{
    private string $assetsDir;

    protected function setUp(): void
    {
        $this->assetsDir = sys_get_temp_dir() . '/online-list-test-assets-' . bin2hex(random_bytes(4));
        mkdir($this->assetsDir, 0777, true);
    }

    protected function tearDown(): void
    {
        @rmdir($this->assetsDir);
    }

    public function testDefaultsHideBotsOnlineAndOnTheMapButListThemInGuilds(): void
    {
        $list = $this->list([]);

        self::assertSame(['Hero'], array_column($list->players($this->records(), 'online'), 'name'));
        self::assertSame(['Hero'], array_column($list->players($this->records(), 'map'), 'name'));

        $guild = $list->players($this->records(), 'guild');
        self::assertSame(['Hero', 'Botty'], array_column($guild, 'name'));
        self::assertFalse($guild[0]['is_bot']);
        self::assertTrue($guild[1]['is_bot']);
    }

    public function testSurfaceSwitchShowsBotsStillMarked(): void
    {
        $list = $this->list(['bots.hide_map' => '0']);

        $map = $list->players($this->records(), 'map');

        self::assertSame(['Hero', 'Botty'], array_column($map, 'name'));
        self::assertTrue($map[1]['is_bot']);
    }

    public function testGuildSwitchHidesBotsWhenTurnedOn(): void
    {
        $list = $this->list(['bots.hide_guild' => '1']);

        self::assertSame(['Hero'], array_column($list->players($this->records(), 'guild'), 'name'));
    }

    public function testMasterSwitchOffShowsBotsUnmarkedEverywhere(): void
    {
        $list = $this->list(['bots.enabled' => '0']);

        foreach (['online', 'map', 'guild'] as $surface) {
            $players = $list->players($this->records(), $surface);
            self::assertSame(['Hero', 'Botty'], array_column($players, 'name'), $surface);
            self::assertFalse($players[1]['is_bot'], $surface);
        }
    }

    /**
     * @param array<string, string> $settings
     */
    private function list(array $settings): OnlinePlayerList
    {
        $repository = new AdminSettingsFakeSettingsRepository();
        foreach ($settings as $key => $value) {
            $repository->put($key, $value, false, new DateTimeImmutable('2026-12-03 12:00:00'));
        }
        $settingsService = new SiteSettingsService(
            $repository,
            new SettingsEncryption(static fn (): string => 'online-list-test-key-0123456789abcde'),
        );
        $botRepository = new ArmoryFakeBotExclusionRepository();
        $botRepository->excludedGuids = [504];

        return new OnlinePlayerList($this->assetsDir, new BotExclusionService($botRepository, $settingsService));
    }

    /**
     * @return list<CharacterRecord>
     */
    private function records(): array
    {
        return [
            $this->record(501, 42, 'Hero'),
            $this->record(504, 45, 'Botty'),
        ];
    }

    private function record(int $guid, int $accountId, string $name): CharacterRecord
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
            online: true,
            totalTimeSeconds: 0,
        );
    }
}
