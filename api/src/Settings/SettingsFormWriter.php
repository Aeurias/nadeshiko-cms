<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Settings;

/**
 * Builds the admin settings write map and stores it in one batch.
 *
 * Writes are collected in a fixed order: general booleans, mail
 * plain settings then the mail secret, Turnstile plain setting then
 * its secret, OAuth plain settings then its secret for every
 * provider (Authentik also writes its issuer URL), session and
 * retention integers, realm settings, player tool toggles, tool
 * cooldowns, the appearance theme, then design token overrides. The
 * whole batch goes to SiteSettingsService once, so a failed write
 * stores nothing.
 *
 * An empty secret field keeps the stored value; a non-empty secret
 * replaces it. An empty design token clears its override after the
 * batch save.
 */
final class SettingsFormWriter
{
    private readonly SettingsValueCollector $collector;

    public function __construct(private readonly SiteSettingsService $settings)
    {
        $this->collector = new SettingsValueCollector();
    }

    /**
     * @param array<string, mixed> $values
     * @param array{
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
     * } $validated
     */
    public function write(array $values, array $validated): void
    {
        /** @var array<string, array{value: string, isSecret: bool}> $writes */
        $writes = [];
        /** @var list<string> $clearedTokens */
        $clearedTokens = [];
        $this->collectGeneralSettings($writes, $values, $validated['home_changelog_display']);
        $this->collectMailSettings($writes, $values, $validated['smtp_port']);
        $this->collectTurnstileSettings($writes, $values);
        (new OAuthSettingsWriter($this->collector))->collect($writes, $values, $validated['authentik_issuer']);
        $this->collectSessionSettings(
            $writes,
            $validated['idle_seconds'],
            $validated['absolute_seconds'],
            $validated['retention_days'],
        );
        $this->collectRealmSettings(
            $writes,
            $values,
            $validated['auth_port'],
            $validated['world_port'],
            $validated['status_cache_seconds'],
        );
        $this->collectToolToggles($writes, $values);
        $this->collectToolCooldowns($writes, $validated['cooldowns']);
        $this->collectAppearanceSettings($writes, $validated['appearance_theme']);
        $this->collectDesignTokens($writes, $clearedTokens, $validated['design_tokens']);

        $this->settings->setMany($writes);
        foreach ($clearedTokens as $key) {
            $this->settings->delete($key);
        }
    }

    /**
     * @param array<string, array{value: string, isSecret: bool}> $writes
     * @param array<string, mixed> $values
     */
    private function collectGeneralSettings(array &$writes, array $values, string $homeChangelogDisplay): void
    {
        $this->collector->toggle($writes, $values, 'registration_enabled', 'registration_enabled');
        $this->collector->plainValue($writes, 'home.changelog_display', $homeChangelogDisplay);
        $this->collector->toggle($writes, $values, 'pages.connect_enabled', 'pages_connect_enabled');
        $this->collector->toggle($writes, $values, 'pages.announcements_enabled', 'pages_announcements_enabled');
        $this->collector->toggle($writes, $values, 'pages.changelog_enabled', 'pages_changelog_enabled');
        $this->collector->toggle($writes, $values, 'pages.armory_enabled', 'pages_armory_enabled');
        $this->collector->toggle($writes, $values, 'pages.boards_enabled', 'pages_boards_enabled');
        $this->collector->toggle($writes, $values, 'pages.tools_enabled', 'pages_tools_enabled');
        $this->collector->toggle($writes, $values, 'pages.map_enabled', 'pages_map_enabled');
        $this->collector->toggle($writes, $values, 'pages.downloads_enabled', 'pages_downloads_enabled');
        $this->collector->toggle($writes, $values, 'pages.features_enabled', 'pages_features_enabled');
        $this->collector->toggle($writes, $values, 'pages.commands_enabled', 'pages_commands_enabled');
        $this->visibility($writes, $values, 'armory_requires_login', 'armory.visibility', 'signed_in');
        $this->visibility($writes, $values, 'guild_requires_login', 'armory.guild_visibility', 'signed_in', 'armory.visibility', 'armory_requires_login');
        $this->visibility($writes, $values, 'map_requires_login', 'map.visibility', 'signed_in');
        $this->collectBotSettings($writes, $values);
        $this->collector->toggle($writes, $values, 'nav.connect_link', 'nav_connect_link');
        $this->collector->toggle($writes, $values, 'nav.armory_link', 'nav_armory_link');
        $this->collector->toggle($writes, $values, 'nav.boards_link', 'nav_boards_link');
        $this->collector->toggle($writes, $values, 'nav.changelog_link', 'nav_changelog_link');
        $this->collector->toggle($writes, $values, 'nav.map_link', 'nav_map_link');
        $this->collector->toggle($writes, $values, 'nav.downloads_link', 'nav_downloads_link');
        $this->collector->toggle($writes, $values, 'nav.features_link', 'nav_features_link');
        $this->collector->toggle($writes, $values, 'nav.commands_link', 'nav_commands_link');
        $navOrder = is_string($values['nav_order'] ?? null) ? $values['nav_order'] : null;
        $this->collector->plainValue($writes, 'nav.order', SettingsFormValues::navOrder($navOrder));
        $this->collector->toggle($writes, $values, 'map.show_on_status', 'map_show_on_status');
        $this->collector->toggle($writes, $values, 'realm.show_online_count', 'realm_show_online_count');
    }

    /**
     * Visibility is stored as 'public', 'signed_in' or 'allowlist'.
     * Turning the switch on keeps an existing allowlist, otherwise it
     * writes signed_in; turning it off always makes the page public.
     *
     * @param array<string, array{value: string, isSecret: bool}> $writes
     * @param array<string, mixed> $values
     */
    private function visibility(array &$writes, array $values, string $postKey, string $settingKey, string $default, ?string $inheritKey = null, ?string $inheritPostKey = null): void
    {
        $required = SettingsFormValues::checkbox($values, $postKey);
        $stored = $this->settings->getPlain($settingKey);
        if ($inheritKey !== null && $inheritPostKey !== null && $stored === null
            && $required === SettingsFormValues::checkbox($values, $inheritPostKey)) {
            $writes[$settingKey] = $writes[$inheritKey] ?? ['value' => $required ? 'signed_in' : 'public', 'isSecret' => false];

            return;
        }

        $current = $stored ?? $default;
        $this->collector->plainValue(
            $writes,
            $settingKey,
            $required ? ($current === 'allowlist' ? 'allowlist' : 'signed_in') : 'public',
        );
    }

    /**
     * @param array<string, array{value: string, isSecret: bool}> $writes
     * @param array<string, mixed> $values
     */
    private function collectBotSettings(array &$writes, array $values): void
    {
        $this->collector->toggle($writes, $values, 'bots.enabled', 'bots_enabled');
        $this->collector->toggle($writes, $values, 'bots.hide_online', 'bots_hide_online');
        $this->collector->toggle($writes, $values, 'bots.hide_map', 'bots_hide_map');
        $this->collector->toggle($writes, $values, 'bots.hide_leaderboards', 'bots_hide_leaderboards');
        $this->collector->toggle($writes, $values, 'bots.hide_guild', 'bots_hide_guild');
        $this->collector->toggle($writes, $values, 'bots.hide_armory', 'bots_hide_armory');
        $this->collector->toggle($writes, $values, 'bots.hide_profile', 'bots_hide_profile');
    }

    /**
     * @param array<string, array{value: string, isSecret: bool}> $writes
     * @param array<string, mixed> $values
     */
    private function collectMailSettings(array &$writes, array $values, ?int $smtpPort): void
    {
        $this->collector->plainText($writes, $values, 'mail.transport', 'mail_transport');
        $this->collector->plainText($writes, $values, 'mail.smtp_host', 'mail_smtp_host');
        $this->collector->plainValue($writes, 'mail.smtp_port', $smtpPort === null ? '' : (string) $smtpPort);
        $this->collector->plainText($writes, $values, 'mail.smtp_encryption', 'mail_smtp_encryption');
        $this->collector->plainText($writes, $values, 'mail.smtp_username', 'mail_smtp_username');
        $this->collector->plainText($writes, $values, 'mail.from_address', 'mail_from_address');
        $this->collector->plainText($writes, $values, 'mail.from_name', 'mail_from_name');
        $this->collector->secret($writes, $values, 'mail.smtp_password', 'mail_smtp_password');
    }

    /**
     * @param array<string, array{value: string, isSecret: bool}> $writes
     * @param array<string, mixed> $values
     */
    private function collectTurnstileSettings(array &$writes, array $values): void
    {
        $this->collector->plainText($writes, $values, 'turnstile.site_key', 'turnstile_site_key');
        $this->collector->plainText($writes, $values, 'turnstile.expected_hostname', 'turnstile_expected_hostname');
        $this->collector->secret($writes, $values, 'turnstile.secret_key', 'turnstile_secret_key');
    }

    /**
     * @param array<string, array{value: string, isSecret: bool}> $writes
     */
    private function collectSessionSettings(
        array &$writes,
        int $idleSeconds,
        int $absoluteSeconds,
        int $retentionDays,
    ): void {
        $this->collector->plainValue($writes, 'session.idle_seconds', (string) $idleSeconds);
        $this->collector->plainValue($writes, 'session.absolute_seconds', (string) $absoluteSeconds);
        $this->collector->plainValue($writes, 'retention.security_event_days', (string) $retentionDays);
    }

    /**
     * @param array<string, array{value: string, isSecret: bool}> $writes
     * @param array<string, mixed> $values
     */
    private function collectRealmSettings(
        array &$writes,
        array $values,
        int $authPort,
        int $worldPort,
        int $statusCacheSeconds,
    ): void {
        $this->collector->plainText($writes, $values, 'realm.name', 'realm_name');
        $this->collector->plainText($writes, $values, 'realm.game_version', 'realm_game_version');
        $this->collector->plainText($writes, $values, 'home.tagline', 'home_tagline');
        $this->collector->plainText($writes, $values, 'realm.display_name', 'realm_display_name');
        $this->collector->plainText($writes, $values, 'realm.realmlist_host', 'realm_realmlist_host');
        $this->collector->plainValue($writes, 'realm.probe_auth_port', (string) $authPort);
        $this->collector->plainValue($writes, 'realm.probe_world_port', (string) $worldPort);
        $this->collector->plainValue($writes, 'realm.status_cache_seconds', (string) $statusCacheSeconds);
    }

    /**
     * @param array<string, array{value: string, isSecret: bool}> $writes
     * @param array<string, mixed> $values
     */
    private function collectToolToggles(array &$writes, array $values): void
    {
        $this->collector->toggle($writes, $values, 'tool.rename.enabled', 'tool_rename_enabled');
        $this->collector->toggle($writes, $values, 'tool.customise.enabled', 'tool_customise_enabled');
        $this->collector->toggle($writes, $values, 'tool.racechange.enabled', 'tool_racechange_enabled');
        $this->collector->toggle($writes, $values, 'tool.deletedrestore.enabled', 'tool_deletedrestore_enabled');
    }

    /**
     * @param array<string, array{value: string, isSecret: bool}> $writes
     * @param array{
     *     unstuck: int,
     *     mail_return: int,
     *     item_restore: int,
     *     dump: int,
     *     rename: int,
     *     customise: int,
     *     racechange: int,
     *     deletedrestore: int
     * } $cooldowns
     */
    private function collectToolCooldowns(array &$writes, array $cooldowns): void
    {
        $this->collector->plainValue($writes, 'tool.unstuck.cooldown_seconds', (string) $cooldowns['unstuck']);
        $this->collector->plainValue($writes, 'tool.mail_return.cooldown_seconds', (string) $cooldowns['mail_return']);
        $this->collector->plainValue($writes, 'tool.item_restore.cooldown_seconds', (string) $cooldowns['item_restore']);
        $this->collector->plainValue($writes, 'tool.dump.cooldown_seconds', (string) $cooldowns['dump']);
        $this->collector->plainValue($writes, 'tool.rename.cooldown_seconds', (string) $cooldowns['rename']);
        $this->collector->plainValue($writes, 'tool.customise.cooldown_seconds', (string) $cooldowns['customise']);
        $this->collector->plainValue($writes, 'tool.racechange.cooldown_seconds', (string) $cooldowns['racechange']);
        $this->collector->plainValue($writes, 'tool.deletedrestore.cooldown_seconds', (string) $cooldowns['deletedrestore']);
    }

    /**
     * @param array<string, array{value: string, isSecret: bool}> $writes
     */
    private function collectAppearanceSettings(array &$writes, string $theme): void
    {
        $this->collector->plainValue($writes, 'appearance.theme', $theme);
    }

    /**
     * @param array<string, array{value: string, isSecret: bool}> $writes
     * @param list<string> $clearedTokens
     * @param array<string, string> $tokens
     */
    private function collectDesignTokens(array &$writes, array &$clearedTokens, array $tokens): void
    {
        foreach ($tokens as $token => $value) {
            $key = DesignTokens::settingKey($token);
            if ($value === '') {
                $clearedTokens[] = $key;
                continue;
            }

            $this->collector->plainValue($writes, $key, $value);
        }
    }
}
