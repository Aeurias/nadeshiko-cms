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
 * Authentik OIDC sign-in behind the generic provider interface.
 *
 * Unlike the fixed-endpoint providers, Authentik endpoints
 * come from OIDC discovery at the configured issuer. The
 * factory performs discovery lazily inside each closure call
 * through an injected transport (no network at wiring time),
 * exchanges the code with HTTP Basic client authentication,
 * and reads the profile from the userinfo endpoint over TLS
 * with the access token, so no ID-token signature handling
 * is needed in v1. PKCE S256 is sent when the handler
 * supplies a code verifier.
 */
final class AuthentikOAuthProvider implements OAuthProviderInterface
{
    /**
     * @param Closure(string, ?string): string $authorizationUrlFactory
     * @param Closure(string, ?string): OAuthUserProfile $codeExchanger
     */
    public function __construct(
        private readonly Closure $authorizationUrlFactory,
        private readonly Closure $codeExchanger,
    ) {
    }

    /**
     * Build the provider from configured Authentik credentials.
     *
     * The config closure returns the issuer URL, client id,
     * client secret and redirect URI. Any empty value fails
     * fast here with a fixed message. The transport closure
     * receives the URL, a form-encoded body (null for GET)
     * and headers, and returns the response body or null on
     * transport failure.
     *
     * @param Closure(): array{issuerUrl: string, clientId: string, clientSecret: string, redirectUri: string} $config
     * @param null|Closure(string, ?string, array<string, string>): ?string $transport
     */
    public static function fromCredentials(Closure $config, ?Closure $transport = null): self
    {
        $values = $config();
        $issuerUrl = rtrim(trim($values['issuerUrl']), '/');
        $clientId = trim($values['clientId']);
        $clientSecret = trim($values['clientSecret']);
        $redirectUri = trim($values['redirectUri']);

        if ($issuerUrl === '' || $clientId === '' || $clientSecret === '' || $redirectUri === '') {
            throw new InvalidArgumentException('Authentik OAuth credentials must be configured.');
        }

        $client = new AuthentikOidcClient(
            $issuerUrl,
            $clientId,
            $clientSecret,
            $redirectUri,
            $transport ?? self::streamTransport(),
        );

        return new self(
            static fn (string $state, ?string $codeVerifier): string => $client->authorizationUrl($state, $codeVerifier),
            static fn (string $code, ?string $codeVerifier): OAuthUserProfile => $client->exchangeCode($code, $codeVerifier),
        );
    }

    /**
     * @return Closure(string, ?string, array<string, string>): ?string
     */
    public static function streamTransport(float $timeoutSeconds = 5.0): Closure
    {
        return static function (string $url, ?string $body, array $headers) use ($timeoutSeconds): ?string {
            $headerLines = '';
            foreach ($headers as $name => $value) {
                $headerLines .= $name . ': ' . $value . "\r\n";
            }

            $options = [
                'method' => $body === null ? 'GET' : 'POST',
                'header' => $headerLines,
                'timeout' => $timeoutSeconds,
                'ignore_errors' => true,
                'follow_location' => 0,
            ];
            if ($body !== null) {
                $options['content'] = $body;
            }

            $result = file_get_contents($url, false, stream_context_create(['http' => $options]));

            return is_string($result) && $result !== '' ? $result : null;
        };
    }

    public function name(): string
    {
        return 'authentik';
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
