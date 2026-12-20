<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use App\Auth\OAuth\OAuthProviderInterface;

/**
 * Enabled OAuth providers plus the values the Steam OpenID flow
 * needs separately.
 */
final readonly class OAuthProviderSet
{
    /**
     * @param array<string, OAuthProviderInterface> $providers
     * @param list<string> $names
     */
    public function __construct(
        public array $providers,
        public array $names,
        public string $steamRealm,
        public string $steamReturnTo,
        public bool $steamEnabled,
    ) {
    }
}
