<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App\Wiring;

use App\App\Wiring\OAuthProviderWiring;
use App\Settings\SettingsEncryption;
use App\Settings\SiteSettingRecord;
use App\Settings\SiteSettingsRepositoryInterface;
use App\Settings\SiteSettingsService;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * A stored `oauth.<name>.enabled` flag may only turn a provider off.
 * Missing credentials always omit it, from the provider set and the
 * login page button list alike.
 */
final class OAuthProviderWiringTest extends TestCase
{
    public function testStoredEnabledFlagWithoutCredentialsOmitsProviderAndLoginButton(): void
    {
        $set = $this->wiring(['oauth.google.enabled' => ['value' => '1']], [])->build();

        self::assertArrayNotHasKey('google', $set->providers);
        self::assertNotContains('google', $set->names);
    }

    public function testUndecryptableStoredSecretWithoutEnvironmentFallbackOmitsProvider(): void
    {
        $set = $this->wiring(
            [
                'oauth.google.enabled' => ['value' => '1'],
                'oauth.google.client_id' => ['value' => 'stored-id'],
                'oauth.google.client_secret' => ['value' => 'not-ciphertext', 'secret' => true],
            ],
            [],
        )->build();

        self::assertArrayNotHasKey('google', $set->providers);
        self::assertNotContains('google', $set->names);
    }

    public function testStoredEnabledFlagWithCredentialsBuildsProviderAndLoginButton(): void
    {
        $set = $this->wiring(
            [
                'oauth.google.enabled' => ['value' => '1'],
                'oauth.google.client_id' => ['value' => 'stored-id'],
            ],
            ['GOOGLE_CLIENT_SECRET' => 'environment-secret'],
        )->build();

        self::assertArrayHasKey('google', $set->providers);
        self::assertContains('google', $set->names);
    }

    public function testStoredDisabledFlagWinsOverEnvironmentCredentials(): void
    {
        $set = $this->wiring(
            ['oauth.google.enabled' => ['value' => '0']],
            [
                'GOOGLE_CLIENT_ID' => 'environment-id',
                'GOOGLE_CLIENT_SECRET' => 'environment-secret',
            ],
        )->build();

        self::assertArrayNotHasKey('google', $set->providers);
        self::assertNotContains('google', $set->names);
    }

    /**
     * @param array<string, array{value: string, secret?: bool}> $stored
     * @param array<string, string> $environment
     */
    private function wiring(array $stored, array $environment): OAuthProviderWiring
    {
        $settings = new SiteSettingsService(
            new OAuthWiringSettingsRepository($stored),
            new SettingsEncryption(static fn (): string => str_repeat('k', 32)),
        );

        return new OAuthProviderWiring(
            $settings,
            static fn (string $name): string => $environment[$name] ?? '',
            'https://wow.example.com',
        );
    }
}

final class OAuthWiringSettingsRepository implements SiteSettingsRepositoryInterface
{
    /**
     * @param array<string, array{value: string, secret?: bool}> $values
     */
    public function __construct(private readonly array $values)
    {
    }

    public function get(string $key): ?SiteSettingRecord
    {
        $entry = $this->values[$key] ?? null;
        if ($entry === null) {
            return null;
        }

        return new SiteSettingRecord(
            $key,
            $entry['secret'] ?? false,
            $entry['value'],
            new DateTimeImmutable('2026-01-01 00:00:00 UTC'),
        );
    }

    public function put(string $key, string $valueText, bool $isSecret, DateTimeImmutable $now): void
    {
    }

    public function delete(string $key): void
    {
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        $keys = array_keys($this->values);
        sort($keys);

        return $keys;
    }

    /**
     * @return list<SiteSettingRecord>
     */
    public function listAll(): array
    {
        $records = [];
        foreach ($this->keys() as $key) {
            $record = $this->get($key);
            if ($record !== null) {
                $records[] = $record;
            }
        }

        return $records;
    }
}
