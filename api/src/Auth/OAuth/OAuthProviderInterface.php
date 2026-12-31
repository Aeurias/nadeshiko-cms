<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth\OAuth;

/**
 * One OAuth provider. Build redirect, exchange code, return
 * profile. Failures throw one fixed message. Store no provider
 * token. PKCE if supplied. name() must match the registration key.
 */
interface OAuthProviderInterface
{
    public function name(): string;

    public function authorizationUrl(string $state, ?string $codeVerifier = null): string;

    public function exchangeCode(string $code, ?string $codeVerifier = null): OAuthUserProfile;
}
