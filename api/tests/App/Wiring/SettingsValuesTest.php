<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App\Wiring;

use App\App\Wiring\SettingsValues;
use App\Settings\SettingsEncryption;
use App\Settings\SiteSettingRecord;
use App\Settings\SiteSettingsRepositoryInterface;
use App\Settings\SiteSettingsService;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class SettingsValuesTest extends TestCase
{
    public function testStoredValueWinsOverTheEnvironment(): void
    {
        $settings = new SettingsValues($this->settingsWith(['turnstile.expected_hostname' => 'stored.example']), static fn (string $name): string => 'env.example');

        self::assertSame('stored.example', $settings->storedThenEnvironment('turnstile.expected_hostname', 'TURNSTILE_EXPECTED_HOSTNAME'));
    }

    public function testEnvironmentIsUsedWhenTheStoredValueIsMissingOrEmpty(): void
    {
        $settings = new SettingsValues($this->settingsWith(['turnstile.expected_hostname' => '']), static fn (string $name): string => 'env.example');

        self::assertSame('env.example', $settings->storedThenEnvironment('turnstile.expected_hostname', 'TURNSTILE_EXPECTED_HOSTNAME'));
    }

    public function testTheSameKeyReadsTheSameValueForTheGuardAndTheVerifier(): void
    {
        // Regression: the verifier once looked up the uppercased name as a
        // settings key, so a stored-only hostname satisfied the guard while
        // the verifier ran unchecked. One resolver now serves both.
        $settings = new SettingsValues($this->settingsWith(['turnstile.expected_hostname' => 'wow.example.com']), static fn (string $name): string => '');

        self::assertSame('wow.example.com', $settings->storedThenEnvironment('turnstile.expected_hostname', 'TURNSTILE_EXPECTED_HOSTNAME'));
        self::assertSame('wow.example.com', $settings->storedThenEnvironment('turnstile.expected_hostname', 'TURNSTILE_EXPECTED_HOSTNAME'));
    }

    /**
     * @param array<string, string> $values
     */
    private function settingsWith(array $values): SiteSettingsService
    {
        return new SiteSettingsService(
            new WiringFakeSettingsRepository($values),
            new SettingsEncryption(static fn (): string => str_repeat('k', 32)),
        );
    }
}

final class WiringFakeSettingsRepository implements SiteSettingsRepositoryInterface
{
    /**
     * @param array<string, string> $values
     */
    public function __construct(private readonly array $values)
    {
    }

    public function get(string $key): ?SiteSettingRecord
    {
        if (!array_key_exists($key, $this->values)) {
            return null;
        }

        return new SiteSettingRecord($key, false, $this->values[$key], new DateTimeImmutable('2026-01-01 00:00:00 UTC'));
    }

    public function put(string $key, string $valueText, bool $isSecret, DateTimeImmutable $now): void
    {
    }

    public function delete(string $key): void
    {
    }

    public function keys(): array
    {
        $keys = array_keys($this->values);
        sort($keys);

        return $keys;
    }

    public function listAll(): array
    {
        return array_values(array_filter(array_map($this->get(...), $this->keys())));
    }
}
