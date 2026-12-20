<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth\OAuth;

use Closure;
use League\OAuth2\Client\Provider\GenericProvider;
use League\OAuth2\Client\Provider\GenericResourceOwner;
use League\OAuth2\Client\Provider\ResourceOwnerInterface;

/**
 * LinkedIn sign-in as a configuration of the shared League flow.
 *
 * LinkedIn's web flow has no PKCE parameters, so the definition
 * disables PKCE and a supplied code verifier is accepted and
 * ignored. The profile reads sub as the stable user id and takes
 * the email and name only from the userinfo response.
 */
final class LinkedInOAuthProvider extends LeagueOAuthProvider
{
    /**
     * @param Closure(): array{clientId: string, clientSecret: string, redirectUri: string} $config
     */
    public static function fromLeagueCredentials(Closure $config): self
    {
        return self::fromDefinition($config, new LeagueOAuthProviderDefinition(
            label: 'LinkedIn',
            providerClass: GenericProvider::class,
            scopes: ['openid', 'profile', 'email'],
            pkce: false,
            profile: static function (ResourceOwnerInterface $owner): OAuthUserProfile {
                $details = $owner instanceof GenericResourceOwner ? $owner->toArray() : [];

                return new OAuthUserProfile(
                    OAuthProfileFields::identifier($details['sub'] ?? null),
                    OAuthProfileFields::stringOrNull($details['email'] ?? null),
                    OAuthProfileFields::stringOrNull($details['name'] ?? null),
                );
            },
            authorizeUrl: 'https://www.linkedin.com/oauth/v2/authorization',
            accessTokenUrl: 'https://www.linkedin.com/oauth/v2/accessToken',
            resourceOwnerUrl: 'https://api.linkedin.com/v2/userinfo',
            scopeSeparator: ' ',
        ));
    }

    public function name(): string
    {
        return 'linkedin';
    }
}
