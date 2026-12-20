<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth\OAuth;

use App\Auth\OAuth\OAuthExchangeException;
use App\Auth\OAuth\OAuthUserProfile;
use App\Auth\OAuth\SlackOAuthProvider;
use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SlackOAuthProviderTest extends TestCase
{
    public function testNameAndAuthorizationUrlPassthrough(): void
    {
        $provider = new SlackOAuthProvider(
            static fn (string $state, ?string $codeVerifier = null): string => 'https://slack.example/authorize?state=' . $state,
            static fn (string $code, ?string $codeVerifier = null): OAuthUserProfile => new OAuthUserProfile('U1', 'user@example.com', 'User One'),
        );

        self::assertSame('slack', $provider->name());
        self::assertStringContainsString('state=state.test', $provider->authorizationUrl('state.test'));
    }

    public function testExchangeCodeParsesAuthedUserAndProfile(): void
    {
        $requests = [];
        $transport = static function (string $url, ?string $body, array $headers) use (&$requests): string {
            $requests[] = [$url, $body, $headers];
            if (str_contains($url, 'oauth.v2.access')) {
                return '{"ok":true,"team":{"id":"T42"},"authed_user":{"id":"U42","access_token":"xoxp-test"}}';
            }

            return '{"ok":true,"user":{"id":"U42","name":"userone","profile":{"display_name":"User One","email":"user@example.com"}}}';
        };
        $provider = SlackOAuthProvider::fromCredentials(
            static fn (): array => [
                'clientId' => 'cid',
                'clientSecret' => 'secret',
                'redirectUri' => 'https://wow.example.com/auth/oauth/slack/callback',
            ],
            $transport,
        );

        $profile = $provider->exchangeCode('code-abc');

        self::assertSame('T42:U42', $profile->providerUserId);
        self::assertSame('user@example.com', $profile->email);
        self::assertSame('User One', $profile->displayName);
        self::assertCount(2, $requests);
        self::assertSame('Bearer xoxp-test', $requests[1][2]['Authorization'] ?? '');
    }

    public function testExchangeFailureIsScrubbed(): void
    {
        $transport = static function (string $url, ?string $body, array $headers): ?string {
            throw new RuntimeException('secret transport detail');
        };
        $provider = SlackOAuthProvider::fromCredentials(
            static fn (): array => [
                'clientId' => 'cid',
                'clientSecret' => 'secret',
                'redirectUri' => 'https://wow.example.com/auth/oauth/slack/callback',
            ],
            $transport,
        );

        try {
            $provider->exchangeCode('code-abc');
            self::fail('Expected OAuthExchangeException.');
        } catch (OAuthExchangeException $exception) {
            self::assertSame('OAuth exchange failed.', $exception->getMessage());
            self::assertStringNotContainsString('secret transport detail', $exception->getMessage());
        }
    }

    public function testFromCredentialsBuildsAuthorizationUrlOffline(): void
    {
        $provider = SlackOAuthProvider::fromCredentials(
            static fn (): array => [
                'clientId' => 'cid',
                'clientSecret' => 'secret',
                'redirectUri' => 'https://wow.example.com/auth/oauth/slack/callback',
            ],
            static fn (string $url, ?string $body, array $headers): ?string => null,
        );

        $url = $provider->authorizationUrl('state.test');
        $query = [];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        self::assertStringContainsString('slack.com/oauth/v2/authorize', $url);
        self::assertSame('cid', $query['client_id'] ?? null);
        self::assertSame('identity.basic,identity.email', $query['user_scope'] ?? null);
        self::assertArrayNotHasKey(
            'scope',
            $query,
            'Identity scopes are user scopes; requesting them as bot scopes yields no user token.',
        );
    }

    public function testFromCredentialsRejectsEmptyConfig(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/\A' . preg_quote('Slack OAuth credentials must be configured.', '/') . '\z/');

        SlackOAuthProvider::fromCredentials(
            static fn (): array => ['clientId' => '', 'clientSecret' => 'secret', 'redirectUri' => 'https://wow.example.com/callback'],
            static fn (string $url, ?string $body, array $headers): ?string => null,
        );
    }

}
