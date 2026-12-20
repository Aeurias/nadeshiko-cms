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
use App\Auth\OAuth\XOAuthProvider;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class XOAuthProviderTest extends TestCase
{
    public function testNameAndAuthorizationUrlPassthrough(): void
    {
        $provider = new XOAuthProvider(
            static fn (string $state, ?string $codeVerifier = null): string => 'https://provider.example/authorize?state=' . $state . ($codeVerifier !== null ? '&challenge=present' : ''),
            static fn (string $code, ?string $codeVerifier = null): OAuthUserProfile => new OAuthUserProfile('id-1', 'user@example.com', 'User One'),
        );

        self::assertSame('x', $provider->name());
        self::assertStringContainsString('state=state.test', $provider->authorizationUrl('state.test'));
        self::assertStringContainsString('challenge=present', $provider->authorizationUrl('state.test', 'verifier-value'));
    }

    public function testExchangeCodeReturnsSeamProfile(): void
    {
        $provider = new XOAuthProvider(
            static fn (string $state, ?string $codeVerifier = null): string => 'https://provider.example/authorize?state=' . $state,
            static fn (string $code, ?string $codeVerifier = null): OAuthUserProfile => new OAuthUserProfile('id-1', null, 'User One'),
        );

        $profile = $provider->exchangeCode('code-abc');

        self::assertSame('id-1', $profile->providerUserId);
        self::assertNull($profile->email);
    }

    public function testExchangeFailureIsScrubbed(): void
    {
        $provider = new XOAuthProvider(
            static fn (string $state, ?string $codeVerifier = null): string => 'https://provider.example/authorize?state=' . $state,
            static function (string $code, ?string $codeVerifier = null): OAuthUserProfile {
                throw new RuntimeException('secret detail');
            },
        );

        try {
            $provider->exchangeCode('code-abc');
            self::fail('Expected OAuthExchangeException.');
        } catch (OAuthExchangeException $exception) {
            self::assertSame('OAuth exchange failed.', $exception->getMessage());
            self::assertStringNotContainsString('secret detail', $exception->getMessage());
        }
    }

    public function testFromLeagueCredentialsBuildsAuthorizationUrlOffline(): void
    {
        $provider = XOAuthProvider::fromLeagueCredentials(
            static fn (): array => [
                'clientId' => 'cid',
                'clientSecret' => 'secret',
                'redirectUri' => 'https://wow.example.com/auth/oauth/x/callback',
            ],
        );

        $url = $provider->authorizationUrl('state.test');

        self::assertStringContainsString('client_id=cid', $url);
        self::assertStringContainsString('redirect_uri=', $url);
        self::assertStringContainsString('users.read', urldecode($url));
    }

    public function testAuthorizationUrlSendsPkceChallengeWhenVerifierSupplied(): void
    {
        $provider = XOAuthProvider::fromLeagueCredentials(
            static fn (): array => [
                'clientId' => 'cid',
                'clientSecret' => 'secret',
                'redirectUri' => 'https://wow.example.com/auth/oauth/x/callback',
            ],
        );

        $url = $provider->authorizationUrl('state.test', 'verifier-value');

        self::assertStringContainsString('code_challenge_method=S256', $url);
        self::assertStringContainsString('code_challenge=', $url);
    }

    public function testExchangeUsesBasicAuthTokenRequestAndBearerProfile(): void
    {
        $calls = [];
        $transport = static function (string $url, ?string $body, array $headers) use (&$calls): string {
            $calls[] = ['url' => $url, 'body' => $body, 'headers' => $headers];

            return $body !== null
                ? '{"access_token":"token-1"}'
                : '{"data":{"id":"42","name":" ","username":"handle"}}';
        };

        $provider = XOAuthProvider::fromLeagueCredentials(
            static fn (): array => [
                'clientId' => 'cid',
                'clientSecret' => 'secret',
                'redirectUri' => 'https://wow.example.com/auth/oauth/x/callback',
            ],
            $transport,
        );

        $profile = $provider->exchangeCode('code-abc', 'verifier-1');

        self::assertSame('42', $profile->providerUserId);
        self::assertNull($profile->email);
        self::assertSame('handle', $profile->displayName);
        self::assertCount(2, $calls);
        self::assertSame('https://api.x.com/2/oauth2/token', $calls[0]['url']);
        self::assertStringContainsString('client_id=cid', (string) $calls[0]['body']);
        self::assertStringContainsString('code_verifier=verifier-1', (string) $calls[0]['body']);
        self::assertSame('Basic ' . base64_encode('cid:secret'), $calls[0]['headers']['Authorization']);
        self::assertSame('https://api.x.com/2/users/me?user.fields=id,name,username', $calls[1]['url']);
        self::assertNull($calls[1]['body']);
        self::assertSame('Bearer token-1', $calls[1]['headers']['Authorization']);
    }

    public function testFromLeagueCredentialsRejectsEmptyConfig(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/\A' . preg_quote('X OAuth credentials must be configured.', '/') . '\z/');

        XOAuthProvider::fromLeagueCredentials(
            static fn (): array => ['clientId' => '', 'clientSecret' => 'secret', 'redirectUri' => 'https://wow.example.com/callback'],
        );
    }
}
