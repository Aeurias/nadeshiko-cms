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
 * Facebook sign-in as a configuration of the shared League flow.
 *
 * The profile response already carries id, name and email, so no
 * extra email-endpoint call is made. PKCE S256 is sent when the
 * handler supplies a code verifier.
 */
final class FacebookOAuthProvider extends LeagueOAuthProvider
{
    /**
     * @param Closure(): array{clientId: string, clientSecret: string, redirectUri: string} $config
     */
    public static function fromLeagueCredentials(Closure $config): self
    {
        return self::fromDefinition($config, new LeagueOAuthProviderDefinition(
            label: 'Facebook',
            providerClass: GenericProvider::class,
            scopes: ['email', 'public_profile'],
            pkce: true,
            profile: static function (ResourceOwnerInterface $owner): OAuthUserProfile {
                $details = $owner instanceof GenericResourceOwner ? $owner->toArray() : [];

                return new OAuthUserProfile(
                    OAuthProfileFields::identifier($details['id'] ?? null),
                    OAuthProfileFields::stringOrNull($details['email'] ?? null),
                    OAuthProfileFields::stringOrNull($details['name'] ?? null),
                );
            },
            authorizeUrl: 'https://www.facebook.com/v21.0/dialog/oauth',
            accessTokenUrl: 'https://graph.facebook.com/v21.0/oauth/access_token',
            resourceOwnerUrl: 'https://graph.facebook.com/me?fields=id,name,email',
            scopeSeparator: ' ',
        ));
    }

    public function name(): string
    {
        return 'facebook';
    }
}
