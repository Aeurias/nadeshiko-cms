<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Settings;

/**
 * Typed reads from the admin settings form.
 *
 * POST names are the flat underscore form of the stored keys. A
 * text field arrives as a string (or an integer), and a checkbox
 * posts '1' when ticked and is absent otherwise. The validator and
 * the writer both read values through these helpers, so they agree
 * on what a posted value means.
 */
final class SettingsFormValues
{
    /**
     * The accepted values for appearance.theme, in display order.
     *
     * @var list<string>
     */
    public const APPEARANCE_THEMES = ['system', 'light', 'dark'];

    /**
     * The accepted home changelog display modes, in display order.
     *
     * @var list<string>
     */
    public const HOME_CHANGELOG_MODES = ['full', 'title', 'hidden'];

    /**
     * The header link keys, in their default order.
     *
     * @var list<string>
     */
    public const NAV_LINKS = ['connect', 'downloads', 'features', 'commands', 'armory', 'boards', 'changelog', 'map'];

    public const string NAV_ORDER_DEFAULT = 'connect,downloads,features,commands,armory,boards,changelog,map';

    /**
     * Normalise a posted or stored header link order.
     *
     * Unknown and duplicate keys are dropped, and any missing link
     * is appended in its default position, so the result always
     * lists every link exactly once.
     */
    public static function navOrder(?string $order): string
    {
        $keys = [];
        foreach (explode(',', (string) $order) as $part) {
            $key = strtolower(trim($part));
            if (in_array($key, self::NAV_LINKS, true) && !in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }

        foreach (self::NAV_LINKS as $key) {
            if (!in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }

        return implode(',', $keys);
    }

    /**
     * Read the home changelog radio. An absent field means the default,
     * full; a posted value is accepted case-insensitively and returned
     * lowercase. Anything else returns null, so the whole save is
     * rejected before a write.
     *
     * @param array<string, mixed> $values
     */
    public static function homeChangelogDisplay(array $values, string $key): ?string
    {
        if (!array_key_exists($key, $values)) {
            return 'full';
        }

        $value = $values[$key];
        if (!is_string($value)) {
            return null;
        }

        $value = strtolower(trim($value));

        return in_array($value, self::HOME_CHANGELOG_MODES, true) ? $value : null;
    }

    /**
     * Read the appearance radio. An absent field means the default,
     * system; a posted value is accepted case-insensitively and
     * returned lowercase. Anything else returns null, so the whole
     * save is rejected before a write.
     *
     * @param array<string, mixed> $values
     */
    public static function appearanceTheme(array $values, string $key): ?string
    {
        if (!array_key_exists($key, $values)) {
            return 'system';
        }

        $value = $values[$key];
        if (!is_string($value)) {
            return null;
        }

        $value = strtolower(trim($value));

        return in_array($value, self::APPEARANCE_THEMES, true) ? $value : null;
    }

    /**
     * @param array<string, mixed> $values
     */
    public static function rawString(array $values, string $key): string
    {
        $value = $values[$key] ?? null;
        if (is_string($value)) {
            return $value;
        }

        return is_int($value) ? (string) $value : '';
    }

    /**
     * @param array<string, mixed> $values
     */
    public static function checkbox(array $values, string $key): bool
    {
        if (!array_key_exists($key, $values)) {
            return false;
        }

        $value = $values[$key] ?? null;
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return $value === 1;
        }

        if (!is_string($value)) {
            return false;
        }

        return in_array(strtolower(trim($value)), ['1', 'true', 'on', 'yes'], true);
    }
}
