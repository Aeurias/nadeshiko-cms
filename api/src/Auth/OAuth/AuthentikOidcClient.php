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

/**
 * OIDC discovery, authorization URL and profile exchange for Authentik.
 */
final class AuthentikOidcClient
{
    private readonly string $issuerOrigin;

    /**
     * @param Closure(string, ?string, array<string, string>): ?string $transport
     */
    public function __construct(
        private readonly string $issuerUrl,
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly string $redirectUri,
        private readonly Closure $transport,
    ) {
        $this->issuerOrigin = self::issuerOrigin($issuerUrl);
    }

    public function authorizationUrl(string $state, ?string $codeVerifier): string
    {
        $endpoints = $this->discoverEndpoints();
        $authorize = $endpoints['authorization_endpoint'] ?? null;
        if (!is_string($authorize) || $authorize === '') {
            throw new OAuthExchangeException('OAuth exchange failed.');
        }

        $parameters = [
            'client_id' => $this->clientId,
            'redirect_uri' => $this->redirectUri,
            'response_type' => 'code',
            'scope' => 'openid profile email',
            'state' => $state,
        ];
        if ($codeVerifier !== null) {
            $parameters['code_challenge'] = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');
            $parameters['code_challenge_method'] = 'S256';
        }

        return $authorize . '?' . http_build_query($parameters);
    }

    public function exchangeCode(string $code, ?string $codeVerifier): OAuthUserProfile
    {
        $endpoints = $this->discoverEndpoints();
        $tokenEndpoint = self::requiredEndpoint($endpoints['token_endpoint'] ?? null);
        $userinfoEndpoint = self::requiredEndpoint($endpoints['userinfo_endpoint'] ?? null);
        $accessToken = $this->authentikToken($tokenEndpoint, $code, $codeVerifier);

        return $this->authentikProfile($userinfoEndpoint, $accessToken);
    }

    private static function issuerOrigin(string $issuerUrl): string
    {
        $issuerParts = parse_url($issuerUrl);
        $issuerScheme = is_array($issuerParts) ? strtolower($issuerParts['scheme'] ?? '') : '';
        $issuerHost = is_array($issuerParts) ? strtolower($issuerParts['host'] ?? '') : '';
        $isLoopback = in_array($issuerHost, ['localhost', '127.0.0.1', '::1', '[::1]'], true);
        if ($issuerHost === '' || ($issuerScheme !== 'https' && !($issuerScheme === 'http' && $isLoopback))) {
            throw new InvalidArgumentException('Authentik OAuth credentials must be configured.');
        }

        return $issuerScheme . '://' . $issuerHost . (isset($issuerParts['port']) ? ':' . $issuerParts['port'] : '');
    }

    private function requireSameOrigin(mixed $endpoint): string
    {
        if (!is_string($endpoint) || $endpoint === '') {
            throw new OAuthExchangeException('OAuth exchange failed.');
        }

        $parts = parse_url($endpoint);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            throw new OAuthExchangeException('OAuth exchange failed.');
        }

        $origin = strtolower($parts['scheme']) . '://' . strtolower($parts['host'])
            . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if ($origin !== $this->issuerOrigin) {
            throw new OAuthExchangeException('OAuth exchange failed.');
        }

        return $endpoint;
    }

    /**
     * @return array<string, mixed>
     */
    private function discoverEndpoints(): array
    {
        $body = ($this->transport)($this->issuerUrl . '/.well-known/openid-configuration', null, []);
        $decoded = $body === null ? null : json_decode($body, true);
        if (!is_array($decoded)) {
            throw new OAuthExchangeException('OAuth exchange failed.');
        }

        $discoveredIssuer = $decoded['issuer'] ?? null;
        if (!is_string($discoveredIssuer) || rtrim($discoveredIssuer, '/') !== $this->issuerUrl) {
            throw new OAuthExchangeException('OAuth exchange failed.');
        }

        foreach (['authorization_endpoint', 'token_endpoint', 'userinfo_endpoint'] as $endpointKey) {
            if (isset($decoded[$endpointKey])) {
                $decoded[$endpointKey] = $this->requireSameOrigin($decoded[$endpointKey]);
            }
        }

        return $decoded;
    }

    private static function requiredEndpoint(mixed $endpoint): string
    {
        if (!is_string($endpoint) || $endpoint === '') {
            throw new OAuthExchangeException('OAuth exchange failed.');
        }

        return $endpoint;
    }

    private function authentikToken(string $tokenEndpoint, string $code, ?string $codeVerifier): string
    {
        $form = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->redirectUri,
        ];
        if ($codeVerifier !== null) {
            $form['code_verifier'] = $codeVerifier;
        }

        $tokenBody = ($this->transport)(
            $tokenEndpoint,
            http_build_query($form),
            [
                'Content-type' => 'application/x-www-form-urlencoded',
                'Authorization' => 'Basic ' . base64_encode($this->clientId . ':' . $this->clientSecret),
            ],
        );
        $tokenData = $tokenBody === null ? null : json_decode($tokenBody, true);
        $accessToken = is_array($tokenData) ? ($tokenData['access_token'] ?? null) : null;
        if (!is_string($accessToken) || $accessToken === '') {
            throw new OAuthExchangeException('OAuth exchange failed.');
        }

        return $accessToken;
    }

    private function authentikProfile(string $userinfoEndpoint, string $accessToken): OAuthUserProfile
    {
        $infoBody = ($this->transport)(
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
    }
}
