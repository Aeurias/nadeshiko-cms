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
 * Slack sign-in behind the generic provider interface.
 *
 * Slack's OAuth v2 token response is not the standard shape
 * (the user token lives at authed_user.access_token), so the
 * factory uses manual form posts through an injected
 * transport instead of League. Slack does not accept PKCE,
 * so a supplied code verifier is accepted and ignored.
 * Identity scopes are identity.basic and identity.email,
 * requested as user scopes so the exchange returns a user
 * token; the profile comes from users.info with that token.
 */
final class SlackOAuthProvider implements OAuthProviderInterface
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
     * Build the provider from configured Slack credentials.
     *
     * The config closure returns the client id, client secret
     * and redirect URI. Any empty value fails fast here with a
     * fixed message. The transport closure receives the URL, a
     * form-encoded body (null for GET) and headers, and returns
     * the response body or null on transport failure.
     *
     * @param Closure(): array{clientId: string, clientSecret: string, redirectUri: string} $config
     * @param null|Closure(string, ?string, array<string, string>): ?string $transport
     */
    public static function fromCredentials(Closure $config, ?Closure $transport = null): self
    {
        $values = $config();
        $clientId = trim($values['clientId']);
        $clientSecret = trim($values['clientSecret']);
        $redirectUri = trim($values['redirectUri']);

        if ($clientId === '' || $clientSecret === '' || $redirectUri === '') {
            throw new InvalidArgumentException('Slack OAuth credentials must be configured.');
        }

        $transport ??= self::streamTransport();

        return new self(
            static function (string $state, ?string $codeVerifier) use ($clientId, $redirectUri): string {
                $parameters = [
                    'client_id' => $clientId,
                    'redirect_uri' => $redirectUri,
                    'user_scope' => 'identity.basic,identity.email',
                    'state' => $state,
                ];

                return 'https://slack.com/oauth/v2/authorize?' . http_build_query($parameters);
            },
            static function (string $code, ?string $codeVerifier) use ($clientId, $clientSecret, $redirectUri, $transport): OAuthUserProfile {
                try {
                    return self::exchangeSlackCode($transport, $code, $clientId, $clientSecret, $redirectUri);
                } catch (Throwable) {
                    throw new OAuthExchangeException('OAuth exchange failed.');
                }
            },
        );
    }

    private static function exchangeSlackCode(
        Closure $transport,
        string $code,
        string $clientId,
        string $clientSecret,
        string $redirectUri,
    ): OAuthUserProfile {
        $tokenData = self::slackTokenResponse($transport, $code, $clientId, $clientSecret, $redirectUri);
        $authedUser = $tokenData['authed_user'] ?? null;
        $authedUser = is_array($authedUser) ? $authedUser : [];
        $userToken = self::requiredString($authedUser['access_token'] ?? null);
        $userId = self::requiredString($authedUser['id'] ?? null);
        $team = $tokenData['team'] ?? null;
        $team = is_array($team) ? $team : [];
        $teamId = self::requiredString($team['enterprise_id'] ?? $team['id'] ?? null);
        $user = self::slackUser($transport, $userToken, $userId);

        return self::slackProfile($user, $userId, $teamId);
    }

    /**
     * @return array<string, mixed>
     */
    private static function slackTokenResponse(
        Closure $transport,
        string $code,
        string $clientId,
        string $clientSecret,
        string $redirectUri,
    ): array {
        $tokenBody = $transport(
            'https://slack.com/api/oauth.v2.access',
            http_build_query([
                'code' => $code,
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'redirect_uri' => $redirectUri,
            ]),
            ['Content-type' => 'application/x-www-form-urlencoded'],
        );
        $tokenData = $tokenBody === null ? null : json_decode($tokenBody, true);
        if (!is_array($tokenData) || ($tokenData['ok'] ?? false) !== true) {
            throw new OAuthExchangeException('OAuth exchange failed.');
        }

        return $tokenData;
    }

    /**
     * @return array<string, mixed>
     */
    private static function slackUser(Closure $transport, string $userToken, string $userId): array
    {
        $infoBody = $transport(
            'https://slack.com/api/users.info?user=' . rawurlencode($userId),
            null,
            ['Authorization' => 'Bearer ' . $userToken],
        );
        $infoData = $infoBody === null ? null : json_decode($infoBody, true);
        if (!is_array($infoData) || ($infoData['ok'] ?? false) !== true) {
            throw new OAuthExchangeException('OAuth exchange failed.');
        }

        $user = $infoData['user'] ?? null;
        if (!is_array($user) || ($user['id'] ?? null) !== $userId) {
            throw new OAuthExchangeException('OAuth exchange failed.');
        }

        return $user;
    }

    private static function requiredString(mixed $value): string
    {
        if (!is_string($value) || $value === '') {
            throw new OAuthExchangeException('OAuth exchange failed.');
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function slackProfile(array $user, string $userId, string $teamId): OAuthUserProfile
    {
        $profile = $user['profile'] ?? [];
        $profile = is_array($profile) ? $profile : [];

        $rawEmail = $profile['email'] ?? null;
        $email = is_string($rawEmail) ? $rawEmail : null;

        $rawDisplayName = $profile['display_name'] ?? null;
        $rawName = $user['name'] ?? null;
        $displayName = is_string($rawDisplayName) && trim($rawDisplayName) !== ''
            ? $rawDisplayName
            : (is_string($rawName) ? $rawName : null);

        return new OAuthUserProfile($teamId . ':' . $userId, $email, $displayName);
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
        return 'slack';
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
