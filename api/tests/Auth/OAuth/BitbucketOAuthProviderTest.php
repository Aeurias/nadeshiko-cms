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
use App\Auth\OAuth\BitbucketOAuthProvider;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class BitbucketOAuthProviderTest extends TestCase
{
    public function testNameAndAuthorizationUrlPassthrough(): void
    {
        $provider = new BitbucketOAuthProvider(
            static fn (string $state, ?string $codeVerifier = null): string => 'https://provider.example/authorize?state=' . $state . ($codeVerifier !== null ? '&challenge=present' : ''),
            static fn (string $code, ?string $codeVerifier = null): OAuthUserProfile => new OAuthUserProfile('id-1', 'user@example.com', 'User One'),
        );

        self::assertSame('bitbucket', $provider->name());
        self::assertStringContainsString('state=state.test', $provider->authorizationUrl('state.test'));
        self::assertStringContainsString('challenge=present', $provider->authorizationUrl('state.test', 'verifier-value'));
    }

    public function testExchangeCodeReturnsSeamProfile(): void
    {
        $provider = new BitbucketOAuthProvider(
            static fn (string $state, ?string $codeVerifier = null): string => 'https://provider.example/authorize?state=' . $state,
            static fn (string $code, ?string $codeVerifier = null): OAuthUserProfile => new OAuthUserProfile('id-1', null, 'User One'),
        );

        $profile = $provider->exchangeCode('code-abc');

        self::assertSame('id-1', $profile->providerUserId);
        self::assertNull($profile->email);
    }

    public function testExchangeFailureIsScrubbed(): void
    {
        $provider = new BitbucketOAuthProvider(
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
        $provider = BitbucketOAuthProvider::fromLeagueCredentials(
            static fn (): array => [
                'clientId' => 'cid',
                'clientSecret' => 'secret',
                'redirectUri' => 'https://wow.example.com/auth/oauth/bitbucket/callback',
            ],
        );

        $url = $provider->authorizationUrl('state.test');

        self::assertStringContainsString('client_id=cid', $url);
        self::assertStringContainsString('redirect_uri=', $url);
        self::assertStringContainsString('account', urldecode($url));
    }

    public function testAuthorizationUrlIgnoresVerifier(): void
    {
        $provider = BitbucketOAuthProvider::fromLeagueCredentials(
            static fn (): array => [
                'clientId' => 'cid',
                'clientSecret' => 'secret',
                'redirectUri' => 'https://wow.example.com/auth/oauth/bitbucket/callback',
            ],
        );

        $url = $provider->authorizationUrl('state.test', 'verifier-value');

        self::assertStringNotContainsString('code_challenge', $url);
        self::assertStringNotContainsString('verifier-value', $url);
    }

    public function testExchangeUsesBasicAuthWithoutClientIdOrPkce(): void
    {
        $calls = [];
        $transport = static function (string $url, ?string $body, array $headers) use (&$calls): string {
            $calls[] = ['url' => $url, 'body' => $body, 'headers' => $headers];

            return $body !== null
                ? '{"access_token":"token-2"}'
                : '{"uuid":"{uuid-1}","display_name":" ","nickname":"nick"}';
        };

        $provider = BitbucketOAuthProvider::fromLeagueCredentials(
            static fn (): array => [
                'clientId' => 'cid',
                'clientSecret' => 'secret',
                'redirectUri' => 'https://wow.example.com/auth/oauth/bitbucket/callback',
            ],
            $transport,
        );

        $profile = $provider->exchangeCode('code-abc', 'verifier-1');

        self::assertSame('{uuid-1}', $profile->providerUserId);
        self::assertNull($profile->email);
        self::assertSame('nick', $profile->displayName);
        self::assertCount(2, $calls);
        self::assertStringNotContainsString('client_id', (string) $calls[0]['body']);
        self::assertStringNotContainsString('code_verifier', (string) $calls[0]['body']);
        self::assertSame('Basic ' . base64_encode('cid:secret'), $calls[0]['headers']['Authorization']);
        self::assertSame('https://api.bitbucket.org/2.0/user', $calls[1]['url']);
        self::assertSame('Bearer token-2', $calls[1]['headers']['Authorization']);
    }

    public function testFromLeagueCredentialsRejectsEmptyConfig(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/\A' . preg_quote('Bitbucket OAuth credentials must be configured.', '/') . '\z/');

        BitbucketOAuthProvider::fromLeagueCredentials(
            static fn (): array => ['clientId' => '', 'clientSecret' => 'secret', 'redirectUri' => 'https://wow.example.com/callback'],
        );
    }
}
