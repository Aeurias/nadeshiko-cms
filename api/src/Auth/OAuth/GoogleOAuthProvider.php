<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth\OAuth;

use Closure;
use League\OAuth2\Client\Provider\Google as LeagueGoogle;
use League\OAuth2\Client\Provider\GoogleUser;
use League\OAuth2\Client\Provider\ResourceOwnerInterface;

/**
 * Google sign-in as a configuration of the shared League flow.
 *
 * Google supplies its own endpoints, so none are overridden. Its
 * default scopes already include openid, email and profile, and its
 * scope separator is a space; passing the scopes explicitly keeps
 * the intent readable without changing the URL. PKCE S256 is sent
 * when the handler supplies a code verifier.
 */
final class GoogleOAuthProvider extends LeagueOAuthProvider
{
    /**
     * @param Closure(): array{clientId: string, clientSecret: string, redirectUri: string} $config
     */
    public static function fromLeagueCredentials(Closure $config): self
    {
        return self::fromDefinition($config, new LeagueOAuthProviderDefinition(
            label: 'Google',
            providerClass: LeagueGoogle::class,
            scopes: ['openid', 'email', 'profile'],
            pkce: true,
            profile: static function (ResourceOwnerInterface $owner): OAuthUserProfile {
                return new OAuthUserProfile(
                    OAuthProfileFields::identifier($owner->getId()),
                    $owner instanceof GoogleUser ? $owner->getEmail() : null,
                    $owner instanceof GoogleUser ? $owner->getName() : null,
                );
            },
        ));
    }

    public function name(): string
    {
        return 'google';
    }
}
