<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth\OAuth;

use App\Auth\OAuth\GitHubOAuthProvider;
use App\Auth\OAuth\OAuthExchangeException;
use App\Auth\OAuth\OAuthUserProfile;
use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class GitHubOAuthProviderTest extends TestCase
{
    public function testNameAndAuthorizationUrlPassthrough(): void
    {
        $provider = new GitHubOAuthProvider(
            static fn (string $state): string => 'https://provider.example/authorize?state=' . $state,
            static fn (string $code): OAuthUserProfile => new OAuthUserProfile('12345', null, null),
        );

        self::assertSame('github', $provider->name());
        self::assertSame(
            'https://provider.example/authorize?state=state-xyz',
            $provider->authorizationUrl('state-xyz'),
        );
    }

    public function testExchangeReturnsMappedProfileWithNullEmail(): void
    {
        $seenCode = null;
        $provider = new GitHubOAuthProvider(
            static fn (string $state): string => 'https://provider.example/authorize?state=' . $state,
            static function (string $code) use (&$seenCode): OAuthUserProfile {
                $seenCode = $code;

                return new OAuthUserProfile('12345', null, '  octocat  ');
            },
        );

        $profile = $provider->exchangeCode('code-abc');

        self::assertSame('code-abc', $seenCode);
        self::assertSame('12345', $profile->providerUserId);
        self::assertNull($profile->email);
        self::assertSame('octocat', $profile->displayName);
    }

    public function testExchangeReturnsMappedProfileWithEmail(): void
    {
        $provider = new GitHubOAuthProvider(
            static fn (string $state): string => 'https://provider.example/authorize?state=' . $state,
            static fn (string $code): OAuthUserProfile => new OAuthUserProfile(
                '67890',
                ' User@Example.com ',
                'Mona Lisa',
            ),
        );

        $profile = $provider->exchangeCode('code-abc');

        self::assertSame('67890', $profile->providerUserId);
        self::assertSame('user@example.com', $profile->email);
        self::assertSame('Mona Lisa', $profile->displayName);
    }

    public function testExchangerFailureBecomesFixedExchangeException(): void
    {
        $provider = new GitHubOAuthProvider(
            static fn (string $state): string => 'https://provider.example/authorize?state=' . $state,
            static function (string $code): OAuthUserProfile {
                throw new RuntimeException('provider said no with secret detail');
            },
        );

        try {
            $provider->exchangeCode('code-abc');
            self::fail('A failed exchange must throw OAuthExchangeException.');
        } catch (OAuthExchangeException $exception) {
            self::assertSame('OAuth exchange failed.', $exception->getMessage());
            self::assertStringNotContainsString('secret detail', $exception->getMessage());
        }
    }

    public function testLeagueFactoryBuildsAuthorizationUrlWithoutNetwork(): void
    {
        $provider = GitHubOAuthProvider::fromLeagueCredentials(
            static fn (): array => [
                'clientId' => 'client-123',
                'clientSecret' => 'client-secret-456',
                'redirectUri' => 'https://cms.example.test/auth/oauth/github/callback',
            ],
        );

        $url = $provider->authorizationUrl('state.test');

        self::assertSame('github', $provider->name());
        self::assertStringStartsWith('https://github.com/login/oauth/authorize?', $url);
        self::assertStringContainsString('state=state.test', $url);
        self::assertStringContainsString('client_id=client-123', $url);
        self::assertStringContainsString(
            'redirect_uri=https%3A%2F%2Fcms.example.test%2Fauth%2Foauth%2Fgithub%2Fcallback',
            $url,
        );
        self::assertStringContainsString('scope=read%3Auser%20user%3Aemail', $url);
    }

    public function testLeagueFactoryRejectsEmptyConfigValues(): void
    {
        $configs = [
            ['clientId' => '', 'clientSecret' => 'secret', 'redirectUri' => 'https://cms.example.test/callback'],
            ['clientId' => 'client', 'clientSecret' => '  ', 'redirectUri' => 'https://cms.example.test/callback'],
            ['clientId' => 'client', 'clientSecret' => 'secret', 'redirectUri' => ''],
        ];

        foreach ($configs as $config) {
            $factory = static fn (): array => $config;
            $this->expectEmptyConfigRejected($factory);
        }
    }

    /**
     * @param Closure(): array{clientId: string, clientSecret: string, redirectUri: string} $config
     */
    private function expectEmptyConfigRejected(Closure $config): void
    {
        try {
            GitHubOAuthProvider::fromLeagueCredentials($config);
            self::fail('Empty GitHub OAuth config must be rejected at factory time.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('GitHub OAuth credentials must be configured.', $exception->getMessage());
        }
    }
}
