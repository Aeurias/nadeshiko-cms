<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Http\Support\ArmoryVisibilityGate;
use App\Tests\App\Support\AdminSettingsFakeSettingsRepository;
use App\Settings\SettingsEncryption;
use App\Settings\SiteSettingsService;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class ArmoryVisibilityGateTest extends TestCase
{
    public function testACacheableHeaderIsSentWhilePublic(): void
    {
        $gate = new ArmoryVisibilityGate(null, $this->settings(['armory.visibility' => 'public']));

        self::assertSame('private, max-age=60', $gate->cacheControl());
        self::assertTrue($gate->armoryPublic());
    }

    public function testNoStoreIsSentWhileGated(): void
    {
        $gate = new ArmoryVisibilityGate(null, $this->settings(['armory.visibility' => 'signed_in']));

        self::assertSame('private, no-store', $gate->cacheControl());
    }

    public function testAnAbsentSettingFailsClosed(): void
    {
        $gate = new ArmoryVisibilityGate(null, $this->settings([]));

        self::assertFalse($gate->armoryPublic());
        self::assertFalse($gate->mapPublic());
        self::assertFalse($gate->guildPublic());
        self::assertFalse($gate->armoryShowsBots());
        self::assertSame('private, no-store', $gate->cacheControl());
    }

    public function testGatesFailClosedWithoutSettings(): void
    {
        $gate = new ArmoryVisibilityGate();

        self::assertFalse($gate->armoryPublic());
        self::assertFalse($gate->mapPublic());
        self::assertFalse($gate->guildPublic());
        self::assertFalse($gate->armoryShowsBots());
        self::assertSame('private, no-store', $gate->cacheControl());
    }

    public function testArmoryShowsBotsFollowsTheArmorySwitch(): void
    {
        $hidden = new ArmoryVisibilityGate(null, $this->settings(['bots.hide_armory' => '1']));
        self::assertFalse($hidden->armoryShowsBots());

        $shown = new ArmoryVisibilityGate(null, $this->settings(['bots.hide_armory' => '0']));
        self::assertTrue($shown->armoryShowsBots());

        $featureOff = new ArmoryVisibilityGate(null, $this->settings([
            'bots.enabled' => '0',
            'bots.hide_armory' => '1',
        ]));
        self::assertTrue($featureOff->armoryShowsBots());
    }

    /**
     * @param array<string, string> $values
     */
    private function settings(array $values): SiteSettingsService
    {
        $repository = new AdminSettingsFakeSettingsRepository();
        foreach ($values as $key => $value) {
            $repository->put($key, $value, false, new DateTimeImmutable('2026-12-03 12:00:00'));
        }

        return new SiteSettingsService(
            $repository,
            new SettingsEncryption(static fn (): string => 'gate-test-key-0123456789abcdef0123456789'),
        );
    }
}
