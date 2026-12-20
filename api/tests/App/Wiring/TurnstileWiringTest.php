<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Tests\App\Wiring;

use App\App\Wiring\SettingsValues;
use App\App\Wiring\TurnstileWiring;
use App\Auth\DisabledTurnstileVerifier;
use App\Auth\HttpTurnstileVerifier;
use App\Settings\SettingsEncryption;
use App\Settings\SiteSettingsService;
use App\Tests\App\Support\ArmoryFakeSiteSettingsRepository;
use PHPUnit\Framework\TestCase;

final class TurnstileWiringTest extends TestCase
{
    public function testNoConfiguredSecretDisablesTheCheck(): void
    {
        $wiring = TurnstileWiring::create($this->settingsWithSecret(''));

        self::assertInstanceOf(DisabledTurnstileVerifier::class, $wiring);
        self::assertTrue($wiring->verify('', null, 'login')->success);
    }

    public function testAConfiguredSecretUsesTheRealVerifier(): void
    {
        $wiring = TurnstileWiring::create($this->settingsWithSecret('a-secret'));

        self::assertInstanceOf(HttpTurnstileVerifier::class, $wiring);
    }

    private function settingsWithSecret(string $secret): SettingsValues
    {
        $settings = new SiteSettingsService(
            new ArmoryFakeSiteSettingsRepository(),
            new SettingsEncryption(static fn (): string => 'a-test-key-that-is-long-enough-for-validation'),
        );

        return new SettingsValues(
            $settings,
            static fn (string $name): string => $name === 'TURNSTILE_SECRET_KEY' ? $secret : '',
        );
    }
}
