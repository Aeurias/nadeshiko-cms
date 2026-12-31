<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Settings;

use App\RateLimit\ProgressiveDelayPolicy;
use App\Session\SessionService;
use Throwable;

/**
 * Settings form data assembly. Plain values render stored-or-
 * default. Secrets NEVER render: the page gets a boolean meaning
 * "a non-empty secret is stored", nothing more. Shipping secret
 * values to the browser in a form field is how they end up in
 * screenshots, logs and shoulder surfs. Do not.
 */
final class SettingsFormReader
{
    public function __construct(private readonly SiteSettingsService $settings)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function formData(string $csrfToken): array
    {
        return [
            'csrf_token' => $csrfToken,
            'registration_enabled' => $this->settings->getBool('registration_enabled', true),
            'home_changelog_display' => self::homeChangelogDisplay($this->settings->getPlain('home.changelog_display')),
            'appearance_theme' => self::appearanceTheme($this->settings->getPlain('appearance.theme')),
            'mail_transport' => $this->settings->getPlain('mail.transport', '') ?? '',
            'mail_smtp_host' => $this->settings->getPlain('mail.smtp_host', '') ?? '',
            'mail_smtp_port' => $this->settings->getInt('mail.smtp_port', null),
            'mail_smtp_encryption' => $this->settings->getPlain('mail.smtp_encryption', 'tls') ?? 'tls',
            'mail_smtp_username' => $this->settings->getPlain('mail.smtp_username', '') ?? '',
            'mail_from_address' => $this->settings->getPlain('mail.from_address', '') ?? '',
            'mail_from_name' => $this->settings->getPlain('mail.from_name', '') ?? '',
            'turnstile_site_key' => $this->settings->getPlain('turnstile.site_key', '') ?? '',
            'turnstile_expected_hostname' => $this->settings->getPlain('turnstile.expected_hostname', '') ?? '',
            'session_idle_seconds' => $this->settings->getInt('session.idle_seconds', SessionService::IDLE_TIMEOUT_SECONDS),
            'session_absolute_seconds' => $this->settings->getInt('session.absolute_seconds', SessionService::ABSOLUTE_TIMEOUT_SECONDS),
            'retention_security_event_days' => $this->settings->getInt('retention.security_event_days', 180),
            'realm_name' => $this->settings->getPlain('realm.name', '') ?? '',
            'realm_game_version' => $this->settings->getPlain('realm.game_version', '') ?? '',
            'home_tagline' => $this->settings->getPlain('home.tagline', '') ?? '',
            'realm_display_name' => $this->settings->getPlain('realm.display_name', '') ?? '',
            'realm_realmlist_host' => $this->settings->getPlain('realm.realmlist_host', '') ?? '',
            'realm_probe_auth_port' => $this->settings->getInt('realm.probe_auth_port', 3724),
            'realm_probe_world_port' => $this->settings->getInt('realm.probe_world_port', 8085),
            'realm_status_cache_seconds' => $this->settings->getInt('realm.status_cache_seconds', 60),
            'pages_connect_enabled' => $this->settings->getBool('pages.connect_enabled', true),
            'pages_announcements_enabled' => $this->settings->getBool('pages.announcements_enabled', true),
            'pages_changelog_enabled' => $this->settings->getBool('pages.changelog_enabled', true),
            'pages_armory_enabled' => $this->settings->getBool('pages.armory_enabled', true),
            'pages_boards_enabled' => $this->settings->getBool('pages.boards_enabled', true),
            'pages_tools_enabled' => $this->settings->getBool('pages.tools_enabled', true),
            'pages_map_enabled' => $this->settings->getBool('pages.map_enabled', true),
            'pages_downloads_enabled' => $this->settings->getBool('pages.downloads_enabled', true),
            'pages_features_enabled' => $this->settings->getBool('pages.features_enabled', true),
            'pages_commands_enabled' => $this->settings->getBool('pages.commands_enabled', true),
            'armory_requires_login' => $this->settings->getPlain('armory.visibility', 'signed_in') !== 'public',
            'guild_requires_login' => $this->settings->armoryGuildVisibility() !== 'public',
            'map_requires_login' => $this->settings->getPlain('map.visibility', 'signed_in') !== 'public',
            'bots_enabled' => $this->settings->getBool('bots.enabled', true),
            'bots_hide_online' => $this->settings->getBool('bots.hide_online', true),
            'bots_hide_map' => $this->settings->getBool('bots.hide_map', true),
            'bots_hide_leaderboards' => $this->settings->getBool('bots.hide_leaderboards', true),
            'bots_hide_guild' => $this->settings->getBool('bots.hide_guild', false),
            'bots_hide_armory' => $this->settings->getBool('bots.hide_armory', true),
            'bots_hide_profile' => $this->settings->getBool('bots.hide_profile', true),
            'nav_connect_link' => $this->settings->getBool('nav.connect_link', true),
            'nav_armory_link' => $this->settings->getBool('nav.armory_link', true),
            'nav_boards_link' => $this->settings->getBool('nav.boards_link', true),
            'nav_changelog_link' => $this->settings->getBool('nav.changelog_link', true),
            'nav_map_link' => $this->settings->getBool('nav.map_link', true),
            'nav_downloads_link' => $this->settings->getBool('nav.downloads_link', true),
            'nav_features_link' => $this->settings->getBool('nav.features_link', true),
            'nav_commands_link' => $this->settings->getBool('nav.commands_link', true),
            'nav_order' => SettingsFormValues::navOrder($this->settings->getPlain('nav.order')),
            'map_show_on_status' => $this->settings->getBool('map.show_on_status', false),
            'realm_show_online_count' => $this->settings->getBool('realm.show_online_count', true),
            'tool_unstuck_cooldown_seconds' => $this->settings->getInt('tool.unstuck.cooldown_seconds', ProgressiveDelayPolicy::TOOL_UNSTUCK_WINDOW_SECONDS),
            'tool_mail_return_cooldown_seconds' => $this->settings->getInt('tool.mail_return.cooldown_seconds', ProgressiveDelayPolicy::TOOL_MAIL_RETURN_WINDOW_SECONDS),
            'tool_item_restore_cooldown_seconds' => $this->settings->getInt('tool.item_restore.cooldown_seconds', ProgressiveDelayPolicy::TOOL_ITEM_RESTORE_WINDOW_SECONDS),
            'tool_dump_cooldown_seconds' => $this->settings->getInt('tool.dump.cooldown_seconds', ProgressiveDelayPolicy::TOOL_DUMP_WINDOW_SECONDS),
            'tool_rename_cooldown_seconds' => $this->settings->getInt('tool.rename.cooldown_seconds', ProgressiveDelayPolicy::TOOL_RENAME_WINDOW_SECONDS),
            'tool_customise_cooldown_seconds' => $this->settings->getInt('tool.customise.cooldown_seconds', ProgressiveDelayPolicy::TOOL_CUSTOMISE_WINDOW_SECONDS),
            'tool_racechange_cooldown_seconds' => $this->settings->getInt('tool.racechange.cooldown_seconds', ProgressiveDelayPolicy::TOOL_RACE_CHANGE_WINDOW_SECONDS),
            'tool_deletedrestore_cooldown_seconds' => $this->settings->getInt('tool.deletedrestore.cooldown_seconds', ProgressiveDelayPolicy::TOOL_DELETED_RESTORE_WINDOW_SECONDS),
            'tool_rename_enabled' => $this->settings->getBool('tool.rename.enabled', false),
            'tool_customise_enabled' => $this->settings->getBool('tool.customise.enabled', true),
            'tool_racechange_enabled' => $this->settings->getBool('tool.racechange.enabled', false),
            'tool_deletedrestore_enabled' => $this->settings->getBool('tool.deletedrestore.enabled', false),
            'oauth_google_enabled' => $this->settings->getBool('oauth.google.enabled', false),
            'oauth_google_client_id' => $this->settings->getPlain('oauth.google.client_id', '') ?? '',
            'oauth_github_enabled' => $this->settings->getBool('oauth.github.enabled', false),
            'oauth_github_client_id' => $this->settings->getPlain('oauth.github.client_id', '') ?? '',
            'oauth_github_client_secret_configured' => $this->secretConfigured('oauth.github.client_secret'),
            'oauth_discord_enabled' => $this->settings->getBool('oauth.discord.enabled', false),
            'oauth_discord_client_id' => $this->settings->getPlain('oauth.discord.client_id', '') ?? '',
            'oauth_discord_client_secret_configured' => $this->secretConfigured('oauth.discord.client_secret'),
            'oauth_steam_enabled' => $this->settings->getBool('oauth.steam.enabled', false),
            'oauth_steam_realm' => $this->settings->getPlain('oauth.steam.realm', '') ?? '',
            'oauth_steam_return_to' => $this->settings->getPlain('oauth.steam.return_to', '') ?? '',
            'oauth_facebook_enabled' => $this->settings->getBool('oauth.facebook.enabled', false),
            'oauth_facebook_client_id' => $this->settings->getPlain('oauth.facebook.client_id', '') ?? '',
            'oauth_facebook_client_secret_configured' => $this->secretConfigured('oauth.facebook.client_secret'),
            'oauth_x_enabled' => $this->settings->getBool('oauth.x.enabled', false),
            'oauth_x_client_id' => $this->settings->getPlain('oauth.x.client_id', '') ?? '',
            'oauth_x_client_secret_configured' => $this->secretConfigured('oauth.x.client_secret'),
            'oauth_linkedin_enabled' => $this->settings->getBool('oauth.linkedin.enabled', false),
            'oauth_linkedin_client_id' => $this->settings->getPlain('oauth.linkedin.client_id', '') ?? '',
            'oauth_linkedin_client_secret_configured' => $this->secretConfigured('oauth.linkedin.client_secret'),
            'oauth_gitlab_enabled' => $this->settings->getBool('oauth.gitlab.enabled', false),
            'oauth_gitlab_client_id' => $this->settings->getPlain('oauth.gitlab.client_id', '') ?? '',
            'oauth_gitlab_client_secret_configured' => $this->secretConfigured('oauth.gitlab.client_secret'),
            'oauth_bitbucket_enabled' => $this->settings->getBool('oauth.bitbucket.enabled', false),
            'oauth_bitbucket_client_id' => $this->settings->getPlain('oauth.bitbucket.client_id', '') ?? '',
            'oauth_bitbucket_client_secret_configured' => $this->secretConfigured('oauth.bitbucket.client_secret'),
            'oauth_slack_enabled' => $this->settings->getBool('oauth.slack.enabled', false),
            'oauth_slack_client_id' => $this->settings->getPlain('oauth.slack.client_id', '') ?? '',
            'oauth_slack_client_secret_configured' => $this->secretConfigured('oauth.slack.client_secret'),
            'oauth_authentik_enabled' => $this->settings->getBool('oauth.authentik.enabled', false),
            'oauth_authentik_issuer_url' => $this->settings->getPlain('oauth.authentik.issuer_url', '') ?? '',
            'oauth_authentik_client_id' => $this->settings->getPlain('oauth.authentik.client_id', '') ?? '',
            'oauth_authentik_client_secret_configured' => $this->secretConfigured('oauth.authentik.client_secret'),
            'mail_smtp_password_configured' => $this->secretConfigured('mail.smtp_password'),
            'app_url' => rtrim((string) getenv('APP_URL'), '/'),
            'mail_effective' => [
                'transport' => $this->mailEnvironment('MAIL_TRANSPORT'),
                'smtp_host' => $this->mailEnvironment('MAIL_SMTP_HOST'),
                'smtp_port' => $this->mailEnvironment('MAIL_SMTP_PORT'),
                'smtp_encryption' => $this->mailEnvironment('MAIL_SMTP_ENCRYPTION'),
                'smtp_username' => $this->mailEnvironment('MAIL_SMTP_USERNAME'),
                'from_address' => $this->mailEnvironment('MAIL_FROM_ADDRESS'),
                'from_name' => $this->mailEnvironment('MAIL_FROM_NAME'),
            ],
            'turnstile_secret_key_configured' => $this->secretConfigured('turnstile.secret_key'),
            'oauth_google_client_secret_configured' => $this->secretConfigured('oauth.google.client_secret'),
            'design_tokens' => DesignTokens::formFields($this->settings),
            'branding_wordmark_font' => $this->settings->getPlain(BrandingAssets::settingKey(BrandingAssets::KIND_WORDMARK_FONT), '') ?? '',
            'branding_wordmark_image' => $this->settings->getPlain(BrandingAssets::settingKey(BrandingAssets::KIND_WORDMARK_IMAGE), '') ?? '',
            'branding_favicon' => $this->settings->getPlain(BrandingAssets::settingKey(BrandingAssets::KIND_FAVICON), '') ?? '',
        ];
    }

    private function secretConfigured(string $key): bool
    {
        try {
            $value = $this->settings->getSecret($key);
        } catch (Throwable) {
            // An undecryptable secret (for example after an APP_KEY
            // rotation) reads as not configured, so the admin page
            // still opens and the field can be re-entered.
            return false;
        }

        return $value !== null && $value !== '';
    }

    /**
     * Environment value for a mail setting, shown as a field
     * placeholder when nothing is stored. Never called for secrets.
     */
    private function mailEnvironment(string $name): string
    {
        $value = getenv($name);

        return $value === false ? '' : trim($value);
    }

    /**
     * Normalise the stored home changelog mode. An absent or unknown
     * stored value reads as full, so the template only ever sees one
     * of the three accepted values.
     */
    public static function homeChangelogDisplay(?string $stored): string
    {
        $value = strtolower(trim((string) $stored));

        return in_array($value, SettingsFormValues::HOME_CHANGELOG_MODES, true) ? $value : 'full';
    }

    /**
     * Normalise the stored appearance theme. An absent or unknown
     * stored value reads as system, so the template only ever sees
     * one of the three accepted values.
     */
    public static function appearanceTheme(?string $stored): string
    {
        $value = strtolower(trim((string) $stored));

        return in_array($value, SettingsFormValues::APPEARANCE_THEMES, true) ? $value : 'system';
    }
}
