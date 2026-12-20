<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Settings;

use App\RateLimit\ProgressiveDelayPolicy;

/**
 * Validates the admin settings form before anything is written.
 *
 * Every rule runs before the save action touches a setting, so an
 * invalid value never changes stored state. A null result means the
 * handler answers 400 invalid_settings.
 */
final class SettingsFormValidator
{
    /**
     * @param array<string, mixed> $values
     * @return array{
     *     smtp_port: ?int,
     *     idle_seconds: int,
     *     absolute_seconds: int,
     *     retention_days: int,
     *     auth_port: int,
     *     world_port: int,
     *     status_cache_seconds: int,
     *     cooldowns: array{
     *         unstuck: int,
     *         mail_return: int,
     *         item_restore: int,
     *         dump: int,
     *         rename: int,
     *         customise: int,
     *         racechange: int,
     *         deletedrestore: int
     *     },
     *     authentik_issuer: string,
     *     home_changelog_display: string,
     *     appearance_theme: string,
     *     design_tokens: array<string, string>
     * }|null
     */
    public static function validate(array $values): ?array
    {
        $limits = self::validatedLimits($values);
        if ($limits === null) {
            return null;
        }

        $realmPorts = self::validatedRealmPorts($values);
        if ($realmPorts === null) {
            return null;
        }

        $cooldowns = self::validatedCooldowns($values);
        if ($cooldowns === null) {
            return null;
        }

        $authentik = self::validatedAuthentikIssuer($values);
        if ($authentik === null) {
            return null;
        }

        $homeChangelogDisplay = SettingsFormValues::homeChangelogDisplay($values, 'home_changelog_display');
        if ($homeChangelogDisplay === null) {
            return null;
        }

        $appearanceTheme = SettingsFormValues::appearanceTheme($values, 'appearance_theme');
        if ($appearanceTheme === null) {
            return null;
        }

        $designTokens = DesignTokens::validate($values);
        if ($designTokens === null) {
            return null;
        }

        return [
            'smtp_port' => $limits['smtp_port'],
            'idle_seconds' => $limits['idle_seconds'],
            'absolute_seconds' => $limits['absolute_seconds'],
            'retention_days' => $limits['retention_days'],
            'auth_port' => $realmPorts['auth_port'],
            'world_port' => $realmPorts['world_port'],
            'status_cache_seconds' => $realmPorts['status_cache_seconds'],
            'cooldowns' => $cooldowns,
            'authentik_issuer' => $authentik['issuer'],
            'home_changelog_display' => $homeChangelogDisplay,
            'appearance_theme' => $appearanceTheme,
            'design_tokens' => $designTokens,
        ];
    }

    /**
     * @param array<string, mixed> $values
     * @return array{smtp_port: ?int, idle_seconds: int, absolute_seconds: int, retention_days: int}|null
     */
    private static function validatedLimits(array $values): ?array
    {
        $smtpPortRaw = trim(SettingsFormValues::rawString($values, 'mail_smtp_port'));
        $smtpPort = $smtpPortRaw === '' ? null : self::validatedPort($smtpPortRaw);
        // A blank port lets the mailer choose one from the encryption.
        if ($smtpPortRaw !== '' && $smtpPort === null) {
            return null;
        }

        $idleSeconds = self::validatedBoundedInt(SettingsFormValues::rawString($values, 'session_idle_seconds'), 60, 2678400);
        $absoluteSeconds = self::validatedBoundedInt(SettingsFormValues::rawString($values, 'session_absolute_seconds'), 300, 31536000);
        $retentionDays = self::validatedBoundedInt(SettingsFormValues::rawString($values, 'retention_security_event_days'), 1, 3650);
        // Idle must not exceed absolute, or idle expiry could never fire.
        if ($idleSeconds === null
            || $absoluteSeconds === null
            || $retentionDays === null
            || $idleSeconds > $absoluteSeconds) {
            return null;
        }

        return [
            'smtp_port' => $smtpPort,
            'idle_seconds' => $idleSeconds,
            'absolute_seconds' => $absoluteSeconds,
            'retention_days' => $retentionDays,
        ];
    }

    /**
     * @param array<string, mixed> $values
     * @return array{auth_port: int, world_port: int, status_cache_seconds: int}|null
     */
    private static function validatedRealmPorts(array $values): ?array
    {
        $authPort = self::validatedPort(SettingsFormValues::rawString($values, 'realm_probe_auth_port'));
        $worldPort = self::validatedPort(SettingsFormValues::rawString($values, 'realm_probe_world_port'));
        $statusCacheSeconds = self::validatedBoundedInt(SettingsFormValues::rawString($values, 'realm_status_cache_seconds'), 1, 3600);
        if ($authPort === null || $worldPort === null || $statusCacheSeconds === null) {
            return null;
        }

        return [
            'auth_port' => $authPort,
            'world_port' => $worldPort,
            'status_cache_seconds' => $statusCacheSeconds,
        ];
    }

    /**
     * @param array<string, mixed> $values
     * @return array{
     *     unstuck: int,
     *     mail_return: int,
     *     item_restore: int,
     *     dump: int,
     *     rename: int,
     *     customise: int,
     *     racechange: int,
     *     deletedrestore: int
     * }|null
     */
    private static function validatedCooldowns(array $values): ?array
    {
        $unstuck = self::cooldownValue($values, 'tool_unstuck_cooldown_seconds', ProgressiveDelayPolicy::TOOL_UNSTUCK_WINDOW_SECONDS);
        $mailReturn = self::cooldownValue($values, 'tool_mail_return_cooldown_seconds', ProgressiveDelayPolicy::TOOL_MAIL_RETURN_WINDOW_SECONDS);
        $itemRestore = self::cooldownValue($values, 'tool_item_restore_cooldown_seconds', ProgressiveDelayPolicy::TOOL_ITEM_RESTORE_WINDOW_SECONDS);
        $dump = self::cooldownValue($values, 'tool_dump_cooldown_seconds', ProgressiveDelayPolicy::TOOL_DUMP_WINDOW_SECONDS);
        $rename = self::cooldownValue($values, 'tool_rename_cooldown_seconds', ProgressiveDelayPolicy::TOOL_RENAME_WINDOW_SECONDS);
        $customise = self::cooldownValue($values, 'tool_customise_cooldown_seconds', ProgressiveDelayPolicy::TOOL_CUSTOMISE_WINDOW_SECONDS);
        $racechange = self::cooldownValue($values, 'tool_racechange_cooldown_seconds', ProgressiveDelayPolicy::TOOL_RACE_CHANGE_WINDOW_SECONDS);
        $deletedrestore = self::cooldownValue($values, 'tool_deletedrestore_cooldown_seconds', ProgressiveDelayPolicy::TOOL_DELETED_RESTORE_WINDOW_SECONDS);

        if ($unstuck === null
            || $mailReturn === null
            || $itemRestore === null
            || $dump === null
            || $rename === null
            || $customise === null
            || $racechange === null
            || $deletedrestore === null) {
            return null;
        }

        return [
            'unstuck' => $unstuck,
            'mail_return' => $mailReturn,
            'item_restore' => $itemRestore,
            'dump' => $dump,
            'rename' => $rename,
            'customise' => $customise,
            'racechange' => $racechange,
            'deletedrestore' => $deletedrestore,
        ];
    }

    /**
     * @param array<string, mixed> $values
     * @return array{issuer: string}|null
     */
    private static function validatedAuthentikIssuer(array $values): ?array
    {
        $raw = trim(SettingsFormValues::rawString($values, 'oauth_authentik_issuer_url'));
        if ($raw === '') {
            return ['issuer' => ''];
        }

        $issuer = self::validatedIssuerUrl($raw);
        if ($issuer === null) {
            return null;
        }

        return ['issuer' => $issuer];
    }

    private static function validatedIssuerUrl(string $raw): ?string
    {
        $url = rtrim(trim($raw), '/');
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $parts = parse_url($url);
        if (!is_array($parts)
            || strtolower($parts['scheme'] ?? '') !== 'https'
            || ($parts['host'] ?? '') === ''
            || isset($parts['query'])
            || isset($parts['fragment'])
            || isset($parts['user'])
            || isset($parts['pass'])) {
            return null;
        }

        return $url;
    }

    private static function validatedPort(string $raw): ?int
    {
        $value = filter_var(trim($raw), FILTER_VALIDATE_INT);
        if ($value === false || $value < 1 || $value > 65535) {
            return null;
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function cooldownValue(array $values, string $key, int $default): ?int
    {
        $raw = trim(SettingsFormValues::rawString($values, $key));
        if ($raw === '') {
            return $default;
        }

        return self::validatedPositiveInt($raw);
    }

    private static function validatedPositiveInt(string $raw): ?int
    {
        $value = filter_var(trim($raw), FILTER_VALIDATE_INT);
        if ($value === false || $value < 1) {
            return null;
        }

        return $value;
    }

    private static function validatedBoundedInt(string $raw, int $min, int $max): ?int
    {
        $value = self::validatedPositiveInt($raw);
        if ($value === null || $value < $min || $value > $max) {
            return null;
        }

        return $value;
    }
}
