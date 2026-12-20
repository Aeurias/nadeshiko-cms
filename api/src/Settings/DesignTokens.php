<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Settings;

use InvalidArgumentException;

/**
 * Editable design tokens: the closed allowlist, validation and CSS rendering.
 *
 * Each token maps to one CSS custom property and one theme block. Overrides
 * are stored as plain settings under design.tokens.<token>, so an absent or
 * empty setting means the engine default from tokens.css. Token names mirror
 * the CSS alias, and a -dark suffix edits the same alias in the dark theme.
 */
final class DesignTokens
{
    public const PREFIX = 'design.tokens.';

    /**
     * Token name => CSS property and the theme block it belongs to.
     *
     * @var array<string, array{property: string, theme: 'light'|'dark'}>
     */
    private const TOKENS = [
        'accent' => ['property' => '--accent', 'theme' => 'light'],
        'accent-soft' => ['property' => '--accent-soft', 'theme' => 'light'],
        'text' => ['property' => '--text', 'theme' => 'light'],
        'surface' => ['property' => '--surface', 'theme' => 'light'],
        'border' => ['property' => '--border', 'theme' => 'light'],
        'accent-dark' => ['property' => '--accent', 'theme' => 'dark'],
        'accent-soft-dark' => ['property' => '--accent-soft', 'theme' => 'dark'],
        'text-dark' => ['property' => '--text', 'theme' => 'dark'],
        'surface-dark' => ['property' => '--surface', 'theme' => 'dark'],
        'border-dark' => ['property' => '--border', 'theme' => 'dark'],
    ];

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return array_keys(self::TOKENS);
    }

    /**
     * The form field name, following the flat underscore convention.
     */
    public static function postKey(string $token): string
    {
        self::meta($token);

        return 'tokens_' . str_replace('-', '_', $token);
    }

    /**
     * The checkbox that clears one stored override.
     */
    public static function resetKey(string $token): string
    {
        return 'reset_' . self::postKey($token);
    }

    public static function settingKey(string $token): string
    {
        self::meta($token);

        return self::PREFIX . $token;
    }

    public static function label(string $token): string
    {
        $meta = self::meta($token);
        $name = str_ends_with($token, '-dark') ? substr($token, 0, -5) : $token;
        $label = ucfirst(str_replace('-', ' ', $name));

        return $meta['theme'] === 'dark' ? $label . ' (dark)' : $label;
    }

    /**
     * One entry per editable token, with the stored override for the partial.
     *
     * @return list<array{
     *     name: string,
     *     label: string,
     *     property: string,
     *     theme: 'light'|'dark',
     *     post_key: string,
     *     reset_key: string,
     *     value: string,
     *     colour: string
     * }>
     */
    public static function formFields(SiteSettingsService $settings): array
    {
        $fields = [];
        foreach (self::TOKENS as $token => $meta) {
            $value = $settings->getPlain(self::settingKey($token), '') ?? '';
            $fields[] = [
                'name' => $token,
                'label' => self::label($token),
                'property' => $meta['property'],
                'theme' => $meta['theme'],
                'post_key' => self::postKey($token),
                'reset_key' => self::resetKey($token),
                'value' => $value,
                'colour' => self::pickerColour($value),
            ];
        }

        return $fields;
    }

    /**
     * Stored, non-empty overrides keyed by token name.
     *
     * @return array<string, string>
     */
    public static function storedOverrides(SiteSettingsService $settings): array
    {
        $overrides = [];
        foreach (array_keys(self::TOKENS) as $token) {
            $value = $settings->getPlain(self::settingKey($token));
            if ($value !== null && $value !== '') {
                $overrides[$token] = $value;
            }
        }

        return $overrides;
    }

    /**
     * Render the stored overrides as an override stylesheet.
     */
    public static function renderStored(SiteSettingsService $settings): string
    {
        return self::render(self::storedOverrides($settings));
    }

    /**
     * Validate every posted token field before anything is written.
     *
     * Returns token => normalised value for the fields that were posted, where
     * an empty string means clear the override. Unknown posted fields are
     * ignored. A null result means at least one posted value is not a hex
     * colour, and the whole save must be rejected.
     *
     * @param array<string, mixed> $values
     * @return array<string, string>|null
     */
    public static function validate(array $values): ?array
    {
        $validated = [];
        foreach (array_keys(self::TOKENS) as $token) {
            $postKey = self::postKey($token);
            $resetKey = self::resetKey($token);
            $posted = array_key_exists($postKey, $values);
            $reset = array_key_exists($resetKey, $values)
                && SettingsFormValues::checkbox($values, $resetKey);
            if (!$posted && !$reset) {
                continue;
            }

            if ($reset) {
                $validated[$token] = '';
                continue;
            }

            $raw = $values[$postKey];
            if (!is_string($raw)) {
                return null;
            }

            $raw = strtolower(trim($raw));
            if ($raw === '') {
                $validated[$token] = '';
                continue;
            }

            if (!self::isHex($raw)) {
                return null;
            }

            $validated[$token] = $raw;
        }

        return $validated;
    }

    /**
     * Render overrides as CSS, grouped by theme, or '' when none are valid.
     *
     * @param array<string, string> $overrides token => hex colour
     */
    public static function render(array $overrides): string
    {
        $light = [];
        $dark = [];
        foreach (self::TOKENS as $token => $meta) {
            $value = $overrides[$token] ?? '';
            if (!self::isHex($value)) {
                continue;
            }

            $declaration = '    ' . $meta['property'] . ': ' . strtolower($value) . ';';
            if ($meta['theme'] === 'dark') {
                $dark[] = $declaration;
            } else {
                $light[] = $declaration;
            }
        }

        $blocks = [];
        if ($light !== []) {
            $blocks[] = ":root {\n" . implode("\n", $light) . "\n}";
        }
        if ($dark !== []) {
            $blocks[] = "[data-theme=\"dark\"] {\n" . implode("\n", $dark) . "\n}";
        }

        return $blocks === [] ? '' : implode("\n\n", $blocks) . "\n";
    }

    /**
     * @return array{property: string, theme: 'light'|'dark'}
     */
    private static function meta(string $token): array
    {
        if (!isset(self::TOKENS[$token])) {
            throw new InvalidArgumentException('Unknown design token.');
        }

        return self::TOKENS[$token];
    }

    private static function isHex(string $value): bool
    {
        return preg_match('/\A#(?:[0-9a-f]{3}|[0-9a-f]{6})\z/i', $value) === 1;
    }

    private static function pickerColour(string $value): string
    {
        $value = strtolower(trim($value));
        if (preg_match('/\A#[0-9a-f]{3}\z/', $value) === 1) {
            return '#' . $value[1] . $value[1] . $value[2] . $value[2] . $value[3] . $value[3];
        }

        return self::isHex($value) ? $value : '#ffffff';
    }
}
