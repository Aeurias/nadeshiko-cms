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
use App\Auth\OAuth\GitLabOAuthProvider;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class GitLabOAuthProviderTest extends TestCase
{
    public function testNameAndAuthorizationUrlPassthrough(): void
    {
        $provider = new GitLabOAuthProvider(
            static fn (string $state, ?string $codeVerifier = null): string => 'https://provider.example/authorize?state=' . $state . ($codeVerifier !== null ? '&challenge=present' : ''),
            static fn (string $code, ?string $codeVerifier = null): OAuthUserProfile => new OAuthUserProfile('id-1', 'user@example.com', 'User One'),
        );

        self::assertSame('gitlab', $provider->name());
        self::assertStringContainsString('state=state.test', $provider->authorizationUrl('state.test'));
        self::assertStringContainsString('challenge=present', $provider->authorizationUrl('state.test', 'verifier-value'));
    }

    public function testExchangeCodeReturnsSeamProfile(): void
    {
        $provider = new GitLabOAuthProvider(
            static fn (string $state, ?string $codeVerifier = null): string => 'https://provider.example/authorize?state=' . $state,
            static fn (string $code, ?string $codeVerifier = null): OAuthUserProfile => new OAuthUserProfile('id-1', null, 'User One'),
        );

        $profile = $provider->exchangeCode('code-abc');

        self::assertSame('id-1', $profile->providerUserId);
        self::assertNull($profile->email);
    }

    public function testExchangeFailureIsScrubbed(): void
    {
        $provider = new GitLabOAuthProvider(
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
        $provider = GitLabOAuthProvider::fromLeagueCredentials(
            static fn (): array => [
                'clientId' => 'cid',
                'clientSecret' => 'secret',
                'redirectUri' => 'https://wow.example.com/auth/oauth/gitlab/callback',
            ],
        );

        $url = $provider->authorizationUrl('state.test');

        self::assertStringContainsString('client_id=cid', $url);
        self::assertStringContainsString('redirect_uri=', $url);
        self::assertStringContainsString('read_user', urldecode($url));
    }

    public function testFromLeagueCredentialsRejectsEmptyConfig(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/\A' . preg_quote('GitLab OAuth credentials must be configured.', '/') . '\z/');

        GitLabOAuthProvider::fromLeagueCredentials(
            static fn (): array => ['clientId' => '', 'clientSecret' => 'secret', 'redirectUri' => 'https://wow.example.com/callback'],
        );
    }
}
