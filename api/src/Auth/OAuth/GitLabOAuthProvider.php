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
 * GitLab sign-in as a configuration of the shared League flow.
 *
 * The profile prefers public_email over email, and name over
 * username for the display name. PKCE S256 is sent when the
 * handler supplies a code verifier.
 */
final class GitLabOAuthProvider extends LeagueOAuthProvider
{
    /**
     * @param Closure(): array{clientId: string, clientSecret: string, redirectUri: string} $config
     */
    public static function fromLeagueCredentials(Closure $config): self
    {
        return self::fromDefinition($config, new LeagueOAuthProviderDefinition(
            label: 'GitLab',
            providerClass: GenericProvider::class,
            scopes: ['read_user'],
            pkce: true,
            profile: static function (ResourceOwnerInterface $owner): OAuthUserProfile {
                $details = $owner instanceof GenericResourceOwner ? $owner->toArray() : [];

                return new OAuthUserProfile(
                    OAuthProfileFields::identifier($details['id'] ?? null),
                    OAuthProfileFields::stringOrNull($details['public_email'] ?? $details['email'] ?? null),
                    OAuthProfileFields::preferred($details['name'] ?? null, $details['username'] ?? null),
                );
            },
            authorizeUrl: 'https://gitlab.com/oauth/authorize',
            accessTokenUrl: 'https://gitlab.com/oauth/token',
            resourceOwnerUrl: 'https://gitlab.com/api/v4/user',
            scopeSeparator: ' ',
        ));
    }

    public function name(): string
    {
        return 'gitlab';
    }
}
