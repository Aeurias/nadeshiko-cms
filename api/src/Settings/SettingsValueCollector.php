<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Settings;

/**
 * Small collectors shared by the settings writers: one place that turns
 * posted form values into the writes map (setting key to value and
 * secrecy) that SiteSettingsService saves in one batch.
 */
final class SettingsValueCollector
{
    /**
     * @param array<string, array{value: string, isSecret: bool}> $writes
     * @param array<string, mixed> $values
     */
    public function toggle(array &$writes, array $values, string $settingKey, string $postKey): void
    {
        $this->plainValue($writes, $settingKey, SettingsFormValues::checkbox($values, $postKey) ? '1' : '0');
    }

    /**
     * @param array<string, array{value: string, isSecret: bool}> $writes
     * @param array<string, mixed> $values
     */
    public function plainText(array &$writes, array $values, string $settingKey, string $postKey): void
    {
        $this->plainValue($writes, $settingKey, trim(SettingsFormValues::rawString($values, $postKey)));
    }

    /**
     * @param array<string, array{value: string, isSecret: bool}> $writes
     * @param array<string, mixed> $values
     */
    public function secret(array &$writes, array $values, string $settingKey, string $postKey): void
    {
        $secret = SettingsFormValues::rawString($values, $postKey);
        if ($secret !== '') {
            $writes[$settingKey] = ['value' => $secret, 'isSecret' => true];
        }
    }

    /**
     * @param array<string, array{value: string, isSecret: bool}> $writes
     */
    public function plainValue(array &$writes, string $key, string $value): void
    {
        $writes[$key] = ['value' => $value, 'isSecret' => false];
    }
}
