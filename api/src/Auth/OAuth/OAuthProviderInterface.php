<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth\OAuth;

/**
 * One external OAuth 2.0 / OIDC sign-in provider.
 *
 * Implementations build the provider authorization redirect
 * URL for a caller-supplied state value, and exchange a
 * returned authorization code for the provider user's profile.
 * Exchange failures raise OAuthExchangeException with a fixed
 * message; provider error details never reach callers, pages
 * or logs through this interface. No provider token is ever
 * retained by implementations.
 *
 * When a PKCE code verifier is supplied, implementations that
 * support PKCE must send its S256 challenge at authorization
 * time and present the verifier unchanged at exchange time.
 * Providers without PKCE (Steam OpenID) accept and ignore it.
 *
 * The name returned here should match the key under which the
 * handler registers the provider: that key is the provider
 * name stored on identity rows.
 */
interface OAuthProviderInterface
{
    public function name(): string;

    public function authorizationUrl(string $state, ?string $codeVerifier = null): string;

    public function exchangeCode(string $code, ?string $codeVerifier = null): OAuthUserProfile;
}
