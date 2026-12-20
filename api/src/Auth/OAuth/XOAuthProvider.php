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
 * X sign-in as a configuration of the shared transport flow.
 *
 * X requires HTTP Basic client authentication at the token
 * endpoint and PKCE S256 on every flow. League's generic provider
 * sends the client secret in the POST body, so this provider posts
 * the form itself. The profile comes from GET /2/users/me, which
 * returns no email, so the email stays null.
 */
final class XOAuthProvider extends TransportOAuthProvider
{
    /**
     * @param Closure(): array{clientId: string, clientSecret: string, redirectUri: string} $config
     * @param null|Closure(string, ?string, array<string, string>): ?string $transport
     */
    public static function fromLeagueCredentials(Closure $config, ?Closure $transport = null): self
    {
        return self::fromDefinition($config, new TransportOAuthProviderDefinition(
            label: 'X',
            authorizationEndpoint: 'https://x.com/i/oauth2/authorize',
            authorizationParameters: static function (string $state, ?string $codeVerifier, string $clientId, string $redirectUri): array {
                $parameters = [
                    'response_type' => 'code',
                    'client_id' => $clientId,
                    'redirect_uri' => $redirectUri,
                    'scope' => 'users.read',
                    'state' => $state,
                ];
                if ($codeVerifier !== null) {
                    $parameters += self::pkceChallenge($codeVerifier);
                }

                return $parameters;
            },
            tokenEndpoint: 'https://api.x.com/2/oauth2/token',
            tokenParameters: static function (string $code, ?string $codeVerifier, string $clientId, string $redirectUri): array {
                $form = [
                    'grant_type' => 'authorization_code',
                    'code' => $code,
                    'redirect_uri' => $redirectUri,
                    'client_id' => $clientId,
                ];
                if ($codeVerifier !== null) {
                    $form['code_verifier'] = $codeVerifier;
                }

                return $form;
            },
            userinfoEndpoint: 'https://api.x.com/2/users/me?user.fields=id,name,username',
            profile: static function (mixed $infoData): OAuthUserProfile {
                $data = is_array($infoData) ? ($infoData['data'] ?? null) : null;
                if (!is_array($data)) {
                    throw new OAuthExchangeException('OAuth exchange failed.');
                }

                return new OAuthUserProfile(
                    OAuthProfileFields::identifier($data['id'] ?? null),
                    null,
                    OAuthProfileFields::preferred($data['name'] ?? null, $data['username'] ?? null),
                );
            },
        ), $transport);
    }

    public function name(): string
    {
        return 'x';
    }
}
