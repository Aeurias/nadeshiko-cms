<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use App\Settings\SiteSettingsService;
use Closure;
use Throwable;

/**
 * Settings-first reads with environment fallback.
 *
 * A stored value wins. A missing or undecryptable value falls back
 * to the environment and never breaks boot. SiteSettingsService
 * loads the whole table once per request.
 */
final readonly class SettingsValues
{
    /**
     * @param Closure(string): string $environmentValue
     */
    public function __construct(
        private SiteSettingsService $settings,
        private Closure $environmentValue,
    ) {
    }

    public function environment(string $name): string
    {
        return ($this->environmentValue)($name);
    }

    public function plain(string $key): string
    {
        try {
            $value = $this->settings->getPlain($key);
        } catch (Throwable) {
            $value = null;
        }

        return $value ?? $this->environment($key);
    }

    /**
     * A stored setting by its dotted key, falling back to the named
     * environment variable when absent or empty. Use this when the
     * key and the variable have different names, so the reader
     * and any production guard resolve the same value.
     */
    public function storedThenEnvironment(string $key, string $environmentName): string
    {
        try {
            $value = $this->settings->getPlain($key);
        } catch (Throwable) {
            $value = null;
        }

        if ($value !== null && trim($value) !== '') {
            return $value;
        }

        return $this->environment($environmentName);
    }

    public function secret(string $environmentName, string $key): string
    {
        try {
            $value = $this->settings->getSecret($key);
        } catch (Throwable) {
            $value = null;
        }

        return $value ?? $this->environment($environmentName);
    }
}
