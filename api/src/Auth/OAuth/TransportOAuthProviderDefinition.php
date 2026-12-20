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
 * One manual-transport provider expressed as configuration.
 *
 * authorizationParameters and tokenParameters receive the state or
 * code plus the client id and redirect URI, and return ordered form
 * fields so each provider keeps its exact query and body shape.
 * profile receives the decoded userinfo response and owns every
 * provider-specific field choice.
 */
final readonly class TransportOAuthProviderDefinition
{
    /**
     * @param Closure(string, ?string, string, string): array<string, string> $authorizationParameters
     * @param Closure(string, ?string, string, string): array<string, string> $tokenParameters
     * @param Closure(mixed): OAuthUserProfile $profile
     */
    public function __construct(
        public string $label,
        public string $authorizationEndpoint,
        public Closure $authorizationParameters,
        public string $tokenEndpoint,
        public Closure $tokenParameters,
        public string $userinfoEndpoint,
        public Closure $profile,
    ) {
    }
}
