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
 * Discord sign-in as a configuration of the shared League flow.
 *
 * Discord needs a space scope separator instead of League's comma,
 * so the definition sets one. The profile reads id as the stable
 * user id, global_name falling back to username for the display
 * name, and email as null when Discord returns none. PKCE S256 is
 * sent when the handler supplies a code verifier.
 */
final class DiscordOAuthProvider extends LeagueOAuthProvider
{
    /**
     * @param Closure(): array{clientId: string, clientSecret: string, redirectUri: string} $config
     */
    public static function fromLeagueCredentials(Closure $config): self
    {
        return self::fromDefinition($config, new LeagueOAuthProviderDefinition(
            label: 'Discord',
            providerClass: GenericProvider::class,
            scopes: ['identify', 'email'],
            pkce: true,
            profile: static function (ResourceOwnerInterface $owner): OAuthUserProfile {
                $details = $owner instanceof GenericResourceOwner ? $owner->toArray() : [];

                return new OAuthUserProfile(
                    OAuthProfileFields::identifier($details['id'] ?? null),
                    OAuthProfileFields::stringOrNull($details['email'] ?? null),
                    OAuthProfileFields::preferred($details['global_name'] ?? null, $details['username'] ?? null),
                );
            },
            authorizeUrl: 'https://discord.com/oauth2/authorize',
            accessTokenUrl: 'https://discord.com/api/oauth2/token',
            resourceOwnerUrl: 'https://discord.com/api/users/@me',
            scopeSeparator: ' ',
        ));
    }

    public function name(): string
    {
        return 'discord';
    }
}
