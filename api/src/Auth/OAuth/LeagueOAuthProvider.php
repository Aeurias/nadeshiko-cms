<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth\OAuth;

use Closure;
use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Token\AccessToken;
use Throwable;

/**
 * Shared League\OAuth2\Client flow for fixed-endpoint providers.
 *
 * The definition carries the provider class, endpoints, scopes and
 * profile extraction. PKCE S256 is added at authorization time and
 * the verifier is presented at exchange time only for providers that
 * support it. Every exchange failure becomes the fixed
 * OAuthExchangeException message, so no provider detail leaks.
 */
abstract class LeagueOAuthProvider extends AbstractOAuthProvider
{
    /**
     * @param Closure(): array{clientId: string, clientSecret: string, redirectUri: string} $config
     */
    protected static function fromDefinition(Closure $config, LeagueOAuthProviderDefinition $definition): static
    {
        $credentials = self::requireCredentials($config, $definition->label);

        $options = [
            'clientId' => $credentials['clientId'],
            'clientSecret' => $credentials['clientSecret'],
            'redirectUri' => $credentials['redirectUri'],
            'scopes' => $definition->scopes,
            'timeout' => 5.0,
        ];
        if ($definition->authorizeUrl !== null) {
            $options['urlAuthorize'] = $definition->authorizeUrl;
        }
        if ($definition->accessTokenUrl !== null) {
            $options['urlAccessToken'] = $definition->accessTokenUrl;
        }
        if ($definition->resourceOwnerUrl !== null) {
            $options['urlResourceOwnerDetails'] = $definition->resourceOwnerUrl;
        }
        if ($definition->scopeSeparator !== null) {
            $options['scopeSeparator'] = $definition->scopeSeparator;
        }

        $makeProvider = static fn (): AbstractProvider => new ($definition->providerClass)($options);

        return new static(
            static function (string $state, ?string $codeVerifier) use ($makeProvider, $definition): string {
                $parameters = ['state' => $state];
                if ($definition->pkce && $codeVerifier !== null) {
                    $parameters += self::pkceChallenge($codeVerifier);
                }

                return $makeProvider()->getAuthorizationUrl($parameters);
            },
            static function (string $code, ?string $codeVerifier) use ($makeProvider, $definition): OAuthUserProfile {
                try {
                    $provider = $makeProvider();
                    if ($definition->pkce && $codeVerifier !== null) {
                        $provider->setPkceCode($codeVerifier);
                    }

                    $token = $provider->getAccessToken('authorization_code', ['code' => $code]);
                    if (!$token instanceof AccessToken) {
                        throw new OAuthExchangeException('OAuth exchange failed.');
                    }

                    return ($definition->profile)($provider->getResourceOwner($token));
                } catch (Throwable) {
                    throw new OAuthExchangeException('OAuth exchange failed.');
                }
            },
        );
    }
}
