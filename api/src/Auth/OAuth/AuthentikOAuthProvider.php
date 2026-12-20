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

        $issuerParts = parse_url($issuerUrl);
        $issuerScheme = is_array($issuerParts) ? strtolower($issuerParts['scheme'] ?? '') : '';
        $issuerHost = is_array($issuerParts) ? strtolower($issuerParts['host'] ?? '') : '';
        $isLoopback = in_array($issuerHost, ['localhost', '127.0.0.1', '::1', '[::1]'], true);
        if ($issuerHost === '' || ($issuerScheme !== 'https' && !($issuerScheme === 'http' && $isLoopback))) {
            throw new InvalidArgumentException('Authentik OAuth credentials must be configured.');
        }

        $issuerOrigin = $issuerScheme . '://' . $issuerHost . (isset($issuerParts['port']) ? ':' . $issuerParts['port'] : '');
        $requireSameOrigin = static function (mixed $endpoint) use ($issuerOrigin): string {
            if (!is_string($endpoint) || $endpoint === '') {
                throw new OAuthExchangeException('OAuth exchange failed.');
            }

            $parts = parse_url($endpoint);
            if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
                throw new OAuthExchangeException('OAuth exchange failed.');
            }

            $origin = strtolower($parts['scheme']) . '://' . strtolower($parts['host'])
                . (isset($parts['port']) ? ':' . $parts['port'] : '');
            if ($origin !== $issuerOrigin) {
                throw new OAuthExchangeException('OAuth exchange failed.');
            }

            return $endpoint;
        };

        $transport ??= self::streamTransport();

        $discover = static function () use ($issuerUrl, $transport, $requireSameOrigin): array {
            $body = $transport($issuerUrl . '/.well-known/openid-configuration', null, []);
            $decoded = $body === null ? null : json_decode($body, true);
            if (!is_array($decoded)) {
                throw new OAuthExchangeException('OAuth exchange failed.');
            }

            $discoveredIssuer = $decoded['issuer'] ?? null;
            if (!is_string($discoveredIssuer) || rtrim($discoveredIssuer, '/') !== $issuerUrl) {
                throw new OAuthExchangeException('OAuth exchange failed.');
            }

            foreach (['authorization_endpoint', 'token_endpoint', 'userinfo_endpoint'] as $endpointKey) {
                if (isset($decoded[$endpointKey])) {
                    $decoded[$endpointKey] = $requireSameOrigin($decoded[$endpointKey]);
                }
            }

            return $decoded;
        };

        return new self(
            static function (string $state, ?string $codeVerifier) use ($discover, $clientId, $redirectUri): string {
                $endpoints = $discover();
                $authorize = $endpoints['authorization_endpoint'] ?? null;
                if (!is_string($authorize) || $authorize === '') {
                    throw new OAuthExchangeException('OAuth exchange failed.');
                }

                $parameters = [
                    'client_id' => $clientId,
                    'redirect_uri' => $redirectUri,
                    'response_type' => 'code',
                    'scope' => 'openid profile email',
                    'state' => $state,
                ];
                if ($codeVerifier !== null) {
                    $parameters['code_challenge'] = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');
                    $parameters['code_challenge_method'] = 'S256';
                }

                return $authorize . '?' . http_build_query($parameters);
            },
            static function (string $code, ?string $codeVerifier) use ($discover, $clientId, $clientSecret, $redirectUri, $transport): OAuthUserProfile {
                try {
                    $endpoints = $discover();
                    $tokenEndpoint = $endpoints['token_endpoint'] ?? null;
                    $userinfoEndpoint = $endpoints['userinfo_endpoint'] ?? null;
                    if (!is_string($tokenEndpoint) || $tokenEndpoint === ''
                        || !is_string($userinfoEndpoint) || $userinfoEndpoint === '') {
                        throw new OAuthExchangeException('OAuth exchange failed.');
                    }

                    $form = [
                        'grant_type' => 'authorization_code',
                        'code' => $code,
                        'redirect_uri' => $redirectUri,
                    ];
                    if ($codeVerifier !== null) {
                        $form['code_verifier'] = $codeVerifier;
                    }

                    $tokenBody = $transport(
                        $tokenEndpoint,
                        http_build_query($form),
                        [
                            'Content-type' => 'application/x-www-form-urlencoded',
                            'Authorization' => 'Basic ' . base64_encode($clientId . ':' . $clientSecret),
                        ],
                    );
                    $tokenData = $tokenBody === null ? null : json_decode($tokenBody, true);
                    $accessToken = is_array($tokenData) ? ($tokenData['access_token'] ?? null) : null;
                    if (!is_string($accessToken) || $accessToken === '') {
                        throw new OAuthExchangeException('OAuth exchange failed.');
                    }

                    $infoBody = $transport(
                        $userinfoEndpoint,
                        null,
                        ['Authorization' => 'Bearer ' . $accessToken],
                    );
                    $details = $infoBody === null ? null : json_decode($infoBody, true);
                    $details = is_array($details) ? $details : [];

                    $rawId = $details['sub'] ?? null;
                    $providerUserId = is_string($rawId)
                        ? $rawId
                        : (is_int($rawId) ? (string) $rawId : '');

                    $rawEmail = $details['email'] ?? null;
                    $email = is_string($rawEmail) ? $rawEmail : null;

                    $rawName = $details['name'] ?? null;
                    $rawUsername = $details['preferred_username'] ?? null;
                    $displayName = is_string($rawName) && trim($rawName) !== ''
                        ? $rawName
                        : (is_string($rawUsername) ? $rawUsername : null);

                    return new OAuthUserProfile($providerUserId, $email, $displayName);
                } catch (OAuthExchangeException $exception) {
                    throw $exception;
                } catch (Throwable) {
                    throw new OAuthExchangeException('OAuth exchange failed.');
                }
            },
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
