<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use App\Auth\OAuth\AuthentikOAuthProvider;
use App\Auth\OAuth\BitbucketOAuthProvider;
use App\Auth\OAuth\DiscordOAuthProvider;
use App\Auth\OAuth\FacebookOAuthProvider;
use App\Auth\OAuth\GitHubOAuthProvider;
use App\Auth\OAuth\GitLabOAuthProvider;
use App\Auth\OAuth\GoogleOAuthProvider;
use App\Auth\OAuth\LinkedInOAuthProvider;
use App\Auth\OAuth\OAuthProviderInterface;
use App\Auth\OAuth\SlackOAuthProvider;
use App\Auth\OAuth\XOAuthProvider;
use App\Settings\SiteSettingsService;
use Closure;

/**
 * Reads OAuth credentials from settings or the environment and
 * builds every enabled provider.
 *
 * Stored credentials win over environment values. A per-provider
 * `oauth.<name>.enabled` setting overrides the environment-derived
 * default when present, but credentials are still required: a stored
 * '1' never builds a provider with empty credentials. An omitted
 * provider is also absent from the login page button list, because
 * OAuthProviderSet carries one list for both.
 */
final readonly class OAuthProviderWiring
{
    /**
     * @param Closure(string): string $environmentValue
     */
    public function __construct(
        private SiteSettingsService $settings,
        private Closure $environmentValue,
        private string $appUrl,
    ) {
    }

    public function build(): OAuthProviderSet
    {
        $appUrlConfigured = trim($this->appUrl) !== '';

        $steamRealm = $this->credential('steam', 'realm', 'STEAM_REALM');
        $steamReturnTo = $this->credential('steam', 'return_to', 'STEAM_RETURN_TO');

        $enabled = [
            'google' => $this->isEnabled('google', $this->hasClientCredentials('google', 'GOOGLE') && $appUrlConfigured),
            'github' => $this->isEnabled('github', $this->hasClientCredentials('github', 'GITHUB') && $appUrlConfigured),
            'discord' => $this->isEnabled('discord', $this->hasClientCredentials('discord', 'DISCORD') && $appUrlConfigured),
            'steam' => $this->isEnabled('steam', $steamRealm !== '' && $steamReturnTo !== ''),
            'facebook' => $this->isEnabled('facebook', $this->hasClientCredentials('facebook', 'FACEBOOK') && $appUrlConfigured),
            'x' => $this->isEnabled('x', $this->hasClientCredentials('x', 'X') && $appUrlConfigured),
            'linkedin' => $this->isEnabled('linkedin', $this->hasClientCredentials('linkedin', 'LINKEDIN') && $appUrlConfigured),
            'gitlab' => $this->isEnabled('gitlab', $this->hasClientCredentials('gitlab', 'GITLAB') && $appUrlConfigured),
            'bitbucket' => $this->isEnabled('bitbucket', $this->hasClientCredentials('bitbucket', 'BITBUCKET') && $appUrlConfigured),
            'slack' => $this->isEnabled('slack', $this->hasClientCredentials('slack', 'SLACK') && $appUrlConfigured),
            'authentik' => $this->isEnabled('authentik', $this->authentikConfigured($appUrlConfigured)),
        ];

        return new OAuthProviderSet(
            $this->providers($enabled),
            array_keys(array_filter($enabled)),
            $steamRealm,
            $steamReturnTo,
            $enabled['steam'],
        );
    }

    private function authentikConfigured(bool $appUrlConfigured): bool
    {
        return $this->credential('authentik', 'issuer_url', 'AUTHENTIK_ISSUER_URL') !== ''
            && $this->credential('authentik', 'client_id', 'AUTHENTIK_CLIENT_ID') !== ''
            && $this->credential('authentik', 'client_secret', 'AUTHENTIK_CLIENT_SECRET', true) !== ''
            && $appUrlConfigured;
    }

    private function hasClientCredentials(string $provider, string $environmentPrefix): bool
    {
        return $this->credential($provider, 'client_id', $environmentPrefix . '_CLIENT_ID') !== ''
            && $this->credential($provider, 'client_secret', $environmentPrefix . '_CLIENT_SECRET', true) !== '';
    }

    private function isEnabled(string $provider, bool $environmentEnabled): bool
    {
        $stored = $this->settings->getPlain('oauth.' . $provider . '.enabled');

        if ($stored === null) {
            return $environmentEnabled;
        }

        return $environmentEnabled && $stored === '1';
    }

    private function credential(string $provider, string $field, string $environmentName, bool $secret = false): string
    {
        $key = 'oauth.' . $provider . '.' . $field;
        try {
            $stored = $secret ? $this->settings->getSecret($key) : $this->settings->getPlain($key);
        } catch (\Throwable) {
            // An undecryptable stored secret (rotated or short APP_KEY,
            // corrupt row) must fall back to the environment, not abort
            // the whole wiring and disable every route.
            $stored = null;
        }

        return ($stored !== null && trim($stored) !== '')
            ? trim($stored)
            : trim(($this->environmentValue)($environmentName));
    }

    /**
     * @return array{clientId: string, clientSecret: string, redirectUri: string}
     */
    private function leagueCredentials(string $provider, string $environmentPrefix): array
    {
        return [
            'clientId' => $this->credential($provider, 'client_id', $environmentPrefix . '_CLIENT_ID'),
            'clientSecret' => $this->credential($provider, 'client_secret', $environmentPrefix . '_CLIENT_SECRET', true),
            'redirectUri' => $this->redirectUri($provider),
        ];
    }

    private function redirectUri(string $provider): string
    {
        return rtrim($this->appUrl, '/') . '/auth/oauth/' . $provider . '/callback';
    }

    /**
     * @param array<string, bool> $enabled
     * @return array<string, OAuthProviderInterface>
     */
    private function providers(array $enabled): array
    {
        $providers = [];

        if ($enabled['google']) {
            $providers['google'] = GoogleOAuthProvider::fromLeagueCredentials(
                fn (): array => $this->leagueCredentials('google', 'GOOGLE'),
            );
        }
        if ($enabled['github']) {
            $providers['github'] = GitHubOAuthProvider::fromLeagueCredentials(
                fn (): array => $this->leagueCredentials('github', 'GITHUB'),
            );
        }
        if ($enabled['discord']) {
            $providers['discord'] = DiscordOAuthProvider::fromLeagueCredentials(
                fn (): array => $this->leagueCredentials('discord', 'DISCORD'),
            );
        }
        if ($enabled['facebook']) {
            $providers['facebook'] = FacebookOAuthProvider::fromLeagueCredentials(
                fn (): array => $this->leagueCredentials('facebook', 'FACEBOOK'),
            );
        }
        if ($enabled['x']) {
            $providers['x'] = XOAuthProvider::fromLeagueCredentials(
                fn (): array => $this->leagueCredentials('x', 'X'),
            );
        }
        if ($enabled['linkedin']) {
            $providers['linkedin'] = LinkedInOAuthProvider::fromLeagueCredentials(
                fn (): array => $this->leagueCredentials('linkedin', 'LINKEDIN'),
            );
        }
        if ($enabled['gitlab']) {
            $providers['gitlab'] = GitLabOAuthProvider::fromLeagueCredentials(
                fn (): array => $this->leagueCredentials('gitlab', 'GITLAB'),
            );
        }
        if ($enabled['bitbucket']) {
            $providers['bitbucket'] = BitbucketOAuthProvider::fromLeagueCredentials(
                fn (): array => $this->leagueCredentials('bitbucket', 'BITBUCKET'),
            );
        }
        if ($enabled['slack']) {
            $providers['slack'] = SlackOAuthProvider::fromCredentials(
                fn (): array => $this->leagueCredentials('slack', 'SLACK'),
            );
        }
        if ($enabled['authentik']) {
            $providers['authentik'] = AuthentikOAuthProvider::fromCredentials(
                fn (): array => [
                    'issuerUrl' => $this->credential('authentik', 'issuer_url', 'AUTHENTIK_ISSUER_URL'),
                    'clientId' => $this->credential('authentik', 'client_id', 'AUTHENTIK_CLIENT_ID'),
                    'clientSecret' => $this->credential('authentik', 'client_secret', 'AUTHENTIK_CLIENT_SECRET', true),
                    'redirectUri' => $this->redirectUri('authentik'),
                ],
            );
        }

        return $providers;
    }
}
