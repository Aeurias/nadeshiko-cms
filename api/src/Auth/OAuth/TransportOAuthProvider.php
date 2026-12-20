<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth\OAuth;

use Closure;
use Throwable;

/**
 * Shared manual-transport flow for providers League cannot serve.
 *
 * The token request authenticates with HTTP Basic, the userinfo
 * request carries the Bearer token, and the definition decides the
 * exact form fields and profile mapping. No token is retained.
 */
abstract class TransportOAuthProvider extends AbstractOAuthProvider
{
    /**
     * @param Closure(): array{clientId: string, clientSecret: string, redirectUri: string} $config
     * @param null|Closure(string, ?string, array<string, string>): ?string $transport
     */
    protected static function fromDefinition(
        Closure $config,
        TransportOAuthProviderDefinition $definition,
        ?Closure $transport = null,
    ): static {
        $credentials = self::requireCredentials($config, $definition->label);
        $transport ??= static::streamTransport();

        return new static(
            static function (string $state, ?string $codeVerifier) use ($definition, $credentials): string {
                $parameters = ($definition->authorizationParameters)(
                    $state,
                    $codeVerifier,
                    $credentials['clientId'],
                    $credentials['redirectUri'],
                );

                return $definition->authorizationEndpoint . '?' . http_build_query($parameters);
            },
            static function (string $code, ?string $codeVerifier) use ($definition, $credentials, $transport): OAuthUserProfile {
                try {
                    $tokenParameters = ($definition->tokenParameters)(
                        $code,
                        $codeVerifier,
                        $credentials['clientId'],
                        $credentials['redirectUri'],
                    );

                    $tokenBody = $transport(
                        $definition->tokenEndpoint,
                        http_build_query($tokenParameters),
                        [
                            'Content-type' => 'application/x-www-form-urlencoded',
                            'Authorization' => 'Basic ' . base64_encode($credentials['clientId'] . ':' . $credentials['clientSecret']),
                        ],
                    );
                    $tokenData = $tokenBody === null ? null : json_decode($tokenBody, true);
                    $accessToken = is_array($tokenData) ? ($tokenData['access_token'] ?? null) : null;
                    if (!is_string($accessToken) || $accessToken === '') {
                        throw new OAuthExchangeException('OAuth exchange failed.');
                    }

                    $infoBody = $transport(
                        $definition->userinfoEndpoint,
                        null,
                        ['Authorization' => 'Bearer ' . $accessToken],
                    );
                    $infoData = $infoBody === null ? null : json_decode($infoBody, true);

                    return ($definition->profile)($infoData);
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
}
