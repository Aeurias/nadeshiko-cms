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
 * GitHub sign-in as a configuration of the shared League flow.
 *
 * GitHub needs a space scope separator instead of League's comma,
 * so the definition sets one. The profile reads id as the stable
 * user id, name falling back to login for the display name, and
 * email as null for private addresses. PKCE S256 is sent when the
 * handler supplies a code verifier.
 */
final class GitHubOAuthProvider extends LeagueOAuthProvider
{
    /**
     * @param Closure(): array{clientId: string, clientSecret: string, redirectUri: string} $config
     */
    public static function fromLeagueCredentials(Closure $config): self
    {
        return self::fromDefinition($config, new LeagueOAuthProviderDefinition(
            label: 'GitHub',
            providerClass: GenericProvider::class,
            scopes: ['read:user', 'user:email'],
            pkce: true,
            profile: static function (ResourceOwnerInterface $owner): OAuthUserProfile {
                $details = $owner instanceof GenericResourceOwner ? $owner->toArray() : [];

                return new OAuthUserProfile(
                    OAuthProfileFields::identifier($details['id'] ?? null),
                    OAuthProfileFields::stringOrNull($details['email'] ?? null),
                    OAuthProfileFields::preferred($details['name'] ?? null, $details['login'] ?? null),
                );
            },
            authorizeUrl: 'https://github.com/login/oauth/authorize',
            accessTokenUrl: 'https://github.com/login/oauth/access_token',
            resourceOwnerUrl: 'https://api.github.com/user',
            scopeSeparator: ' ',
        ));
    }

    public function name(): string
    {
        return 'github';
    }
}
