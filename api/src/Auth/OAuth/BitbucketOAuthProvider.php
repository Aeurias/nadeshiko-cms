<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth\OAuth;

use Closure;

/**
 * Bitbucket sign-in as a configuration of the shared transport flow.
 *
 * Bitbucket Cloud has no PKCE support, so a supplied code verifier
 * is accepted and ignored; interception resistance rests on the
 * client secret, sent as HTTP Basic at the token endpoint. The
 * profile comes from GET /2.0/user, which carries no email, so the
 * email stays null.
 */
final class BitbucketOAuthProvider extends TransportOAuthProvider
{
    /**
     * @param Closure(): array{clientId: string, clientSecret: string, redirectUri: string} $config
     * @param null|Closure(string, ?string, array<string, string>): ?string $transport
     */
    public static function fromLeagueCredentials(Closure $config, ?Closure $transport = null): self
    {
        return self::fromDefinition($config, new TransportOAuthProviderDefinition(
            label: 'Bitbucket',
            authorizationEndpoint: 'https://bitbucket.org/site/oauth2/authorize',
            authorizationParameters: static fn (string $state, ?string $codeVerifier, string $clientId, string $redirectUri): array => [
                'client_id' => $clientId,
                'redirect_uri' => $redirectUri,
                'response_type' => 'code',
                'scope' => 'account',
                'state' => $state,
            ],
            tokenEndpoint: 'https://bitbucket.org/site/oauth2/access_token',
            tokenParameters: static fn (string $code, ?string $codeVerifier, string $clientId, string $redirectUri): array => [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => $redirectUri,
            ],
            userinfoEndpoint: 'https://api.bitbucket.org/2.0/user',
            profile: static function (mixed $infoData): OAuthUserProfile {
                $details = is_array($infoData) ? $infoData : [];

                return new OAuthUserProfile(
                    OAuthProfileFields::stringOrNull($details['uuid'] ?? null) ?? '',
                    null,
                    OAuthProfileFields::preferred($details['display_name'] ?? null, $details['nickname'] ?? null),
                );
            },
        ), $transport);
    }

    public function name(): string
    {
        return 'bitbucket';
    }
}
