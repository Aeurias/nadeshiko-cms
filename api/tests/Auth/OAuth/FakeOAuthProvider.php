<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth\OAuth;

use App\Auth\OAuth\OAuthExchangeException;
use App\Auth\OAuth\OAuthProviderInterface;
use App\Auth\OAuth\OAuthUserProfile;

final class FakeOAuthProvider implements OAuthProviderInterface
{
    public int $exchangeCalls = 0;
    public ?string $lastCode = null;
    public ?string $lastAuthorizationVerifier = null;
    public ?string $lastCodeVerifier = null;
    public OAuthUserProfile $profile;
    public ?OAuthExchangeException $failure = null;

    public function __construct()
    {
        $this->profile = new OAuthUserProfile('sub-123', 'user@example.com', 'Alice Example');
    }

    public function name(): string
    {
        return 'google';
    }

    public function authorizationUrl(string $state, ?string $codeVerifier = null): string
    {
        $this->lastAuthorizationVerifier = $codeVerifier;

        return 'https://provider.example/authorize?state=' . $state;
    }

    public function exchangeCode(string $code, ?string $codeVerifier = null): OAuthUserProfile
    {
        $this->exchangeCalls++;
        $this->lastCode = $code;
        $this->lastCodeVerifier = $codeVerifier;
        if ($this->failure !== null) {
            throw $this->failure;
        }

        return $this->profile;
    }
}
