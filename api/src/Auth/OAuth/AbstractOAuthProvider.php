<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth\OAuth;

use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Shared plumbing for OAuth providers assembled from two closures.
 *
 * The constructor takes an authorization URL factory and a code
 * exchanger so unit tests can pin behaviour without any HTTP call.
 * Subclasses supply the provider-specific closures through their
 * public factories; this class keeps the interface wrapper, the
 * credential check and the fixed failure messages in one place.
 */
abstract class AbstractOAuthProvider implements OAuthProviderInterface
{
    /**
     * @param Closure(string, ?string): string $authorizationUrlFactory
     * @param Closure(string, ?string): OAuthUserProfile $codeExchanger
     */
    final public function __construct(
        private readonly Closure $authorizationUrlFactory,
        private readonly Closure $codeExchanger,
    ) {
    }

    /**
     * Read and trim credentials, rejecting any empty value at wiring time.
     *
     * @param Closure(): array{clientId: string, clientSecret: string, redirectUri: string} $config
     * @return array{clientId: string, clientSecret: string, redirectUri: string}
     */
    protected static function requireCredentials(Closure $config, string $label): array
    {
        $values = $config();
        $clientId = trim($values['clientId']);
        $clientSecret = trim($values['clientSecret']);
        $redirectUri = trim($values['redirectUri']);

        if ($clientId === '' || $clientSecret === '' || $redirectUri === '') {
            throw new InvalidArgumentException($label . ' OAuth credentials must be configured.');
        }

        return [
            'clientId' => $clientId,
            'clientSecret' => $clientSecret,
            'redirectUri' => $redirectUri,
        ];
    }

    /**
     * @return array{code_challenge: string, code_challenge_method: string}
     */
    protected static function pkceChallenge(string $codeVerifier): array
    {
        return [
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ];
    }

    public function authorizationUrl(string $state, ?string $codeVerifier = null): string
    {
        return ($this->authorizationUrlFactory)($state, $codeVerifier);
    }

    public function exchangeCode(string $code, ?string $codeVerifier = null): OAuthUserProfile
    {
        try {
            return ($this->codeExchanger)($code, $codeVerifier);
        } catch (OAuthExchangeException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new OAuthExchangeException('OAuth exchange failed.');
        }
    }
}
