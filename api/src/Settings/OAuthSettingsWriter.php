<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Settings;

/**
 * OAuth settings writes for the admin settings form.
 *
 * Split out of SettingsFormWriter to keep that class small. Every
 * provider follows the same shape: an enabled toggle, a client id
 * and a write-only client secret. Steam and Authentik have their
 * own fields.
 */
final readonly class OAuthSettingsWriter
{
    public function __construct(private SettingsValueCollector $collector)
    {
    }

    /**
     * @param array<string, array{value: string, isSecret: bool}> $writes
     * @param array<string, mixed>                                $values
     */
    public function collect(array &$writes, array $values, string $authentikIssuer): void
    {
        $this->collectClient($writes, $values, 'google');
        $this->collectClient($writes, $values, 'github');
        $this->collectClient($writes, $values, 'discord');
        $this->collectSteam($writes, $values);
        $this->collectClient($writes, $values, 'facebook');
        $this->collectClient($writes, $values, 'x');
        $this->collectClient($writes, $values, 'linkedin');
        $this->collectClient($writes, $values, 'gitlab');
        $this->collectClient($writes, $values, 'bitbucket');
        $this->collectClient($writes, $values, 'slack');
        $this->collectAuthentik($writes, $values, $authentikIssuer);
    }

    /**
     * @param array<string, array{value: string, isSecret: bool}> $writes
     * @param array<string, mixed>                                $values
     */
    private function collectClient(array &$writes, array $values, string $provider): void
    {
        $this->collector->toggle(
            $writes,
            $values,
            'oauth.' . $provider . '.enabled',
            'oauth_' . $provider . '_enabled',
        );
        $this->collector->plainText(
            $writes,
            $values,
            'oauth.' . $provider . '.client_id',
            'oauth_' . $provider . '_client_id',
        );
        $this->collector->secret(
            $writes,
            $values,
            'oauth.' . $provider . '.client_secret',
            'oauth_' . $provider . '_client_secret',
        );
    }

    /**
     * @param array<string, array{value: string, isSecret: bool}> $writes
     * @param array<string, mixed>                                $values
     */
    private function collectSteam(array &$writes, array $values): void
    {
        $this->collector->toggle($writes, $values, 'oauth.steam.enabled', 'oauth_steam_enabled');
        $this->collector->plainText($writes, $values, 'oauth.steam.realm', 'oauth_steam_realm');
        $this->collector->plainText($writes, $values, 'oauth.steam.return_to', 'oauth_steam_return_to');
    }

    /**
     * @param array<string, array{value: string, isSecret: bool}> $writes
     * @param array<string, mixed>                                $values
     */
    private function collectAuthentik(array &$writes, array $values, string $issuer): void
    {
        $this->collector->toggle($writes, $values, 'oauth.authentik.enabled', 'oauth_authentik_enabled');
        $this->collector->plainValue($writes, 'oauth.authentik.issuer_url', $issuer);
        $this->collector->plainText($writes, $values, 'oauth.authentik.client_id', 'oauth_authentik_client_id');
        $this->collector->secret($writes, $values, 'oauth.authentik.client_secret', 'oauth_authentik_client_secret');
    }
}
