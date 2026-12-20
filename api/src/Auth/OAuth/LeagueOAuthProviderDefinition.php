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
use League\OAuth2\Client\Provider\ResourceOwnerInterface;

/**
 * One League-backed provider expressed as configuration.
 *
 * providerClass chooses the vendored client, the three endpoint
 * fields override its defaults when set, and profile turns the
 * resource owner into the shared profile value object. pkce keeps
 * the provider's real PKCE behaviour: when false, a supplied code
 * verifier is accepted and ignored.
 */
final readonly class LeagueOAuthProviderDefinition
{
    /**
     * @param class-string<AbstractProvider> $providerClass
     * @param list<string> $scopes
     * @param Closure(ResourceOwnerInterface): OAuthUserProfile $profile
     */
    public function __construct(
        public string $label,
        public string $providerClass,
        public array $scopes,
        public bool $pkce,
        public Closure $profile,
        public ?string $authorizeUrl = null,
        public ?string $accessTokenUrl = null,
        public ?string $resourceOwnerUrl = null,
        public ?string $scopeSeparator = null,
    ) {
    }
}
