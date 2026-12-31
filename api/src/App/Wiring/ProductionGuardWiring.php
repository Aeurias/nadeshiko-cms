<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use Closure;
use RuntimeException;

/**
 * Production refuses to boot on implicit configuration.
 */
final class ProductionGuardWiring
{
    /**
     * @param Closure(string): string $environmentValue
     */
    public static function assertDatabaseConfiguration(bool $isProduction, Closure $environmentValue): void
    {
        if (!$isProduction) {
            return;
        }

        $missing = trim($environmentValue('DB_CMS_HOST')) === ''
            || trim($environmentValue('DB_CMS_USER')) === ''
            || trim($environmentValue('DB_ACORE_AUTH_HOST')) === ''
            || trim($environmentValue('DB_ACORE_AUTH_USER')) === ''
            || trim($environmentValue('DB_ACORE_AUTH_PASS')) === ''
            || trim($environmentValue('DB_ACORE_CHARACTERS_HOST')) === ''
            || trim($environmentValue('DB_ACORE_CHARACTERS_USER')) === ''
            || trim($environmentValue('DB_ACORE_CHARACTERS_PASS')) === '';

        if ($missing) {
            throw new RuntimeException('Production database hosts and users must be set explicitly.');
        }
    }

    /**
     * @param Closure(string): string $environmentValue
     */
    public static function assertApplicationConfiguration(
        bool $isProduction,
        SettingsValues $settings,
        Closure $environmentValue,
    ): void {
        if (!$isProduction) {
            return;
        }

        if ($settings->storedThenEnvironment('turnstile.expected_hostname', 'TURNSTILE_EXPECTED_HOSTNAME') === '') {
            throw new RuntimeException('TURNSTILE_EXPECTED_HOSTNAME must be set in production.');
        }

        if (trim($environmentValue('APP_URL')) === '') {
            throw new RuntimeException('APP_URL must be set in production.');
        }

        if (strlen(trim($environmentValue('APP_KEY'))) < 32) {
            throw new RuntimeException('APP_KEY must be at least 32 characters in production.');
        }
    }
}
