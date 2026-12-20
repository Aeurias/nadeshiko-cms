<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth\OAuth;

use App\Auth\OAuth\GoogleOAuthProvider;
use App\Auth\OAuth\OAuthExchangeException;
use App\Auth\OAuth\OAuthUserProfile;
use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class GoogleOAuthProviderTest extends TestCase
{
    public function testNameAndAuthorizationUrlPassthrough(): void
    {
        $provider = new GoogleOAuthProvider(
            static fn (string $state): string => 'https://provider.example/authorize?state=' . $state,
            static fn (string $code): OAuthUserProfile => new OAuthUserProfile('sub-1', null, null),
        );

        self::assertSame('google', $provider->name());
        self::assertSame(
            'https://provider.example/authorize?state=state-xyz',
            $provider->authorizationUrl('state-xyz'),
        );
    }

    public function testExchangeReturnsMappedProfile(): void
    {
        $seenCode = null;
        $provider = new GoogleOAuthProvider(
            static fn (string $state): string => 'https://provider.example/authorize?state=' . $state,
            static function (string $code) use (&$seenCode): OAuthUserProfile {
                $seenCode = $code;

                return new OAuthUserProfile('sub-123', ' User@Example.com ', '  Alice Example  ');
            },
        );

        $profile = $provider->exchangeCode('code-abc');

        self::assertSame('code-abc', $seenCode);
        self::assertSame('sub-123', $profile->providerUserId);
        self::assertSame('user@example.com', $profile->email);
        self::assertSame('Alice Example', $profile->displayName);
    }

    public function testExchangerFailureBecomesFixedExchangeException(): void
    {
        $provider = new GoogleOAuthProvider(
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

    public function testExchangeExceptionFromExchangerPassesThroughUnchanged(): void
    {
        $provider = new GoogleOAuthProvider(
            static fn (string $state): string => 'https://provider.example/authorize?state=' . $state,
            static function (string $code): OAuthUserProfile {
                throw new OAuthExchangeException('OAuth exchange failed.');
            },
        );

        try {
            $provider->exchangeCode('code-abc');
            self::fail('A failed exchange must throw OAuthExchangeException.');
        } catch (OAuthExchangeException $exception) {
            self::assertSame('OAuth exchange failed.', $exception->getMessage());
        }
    }

    public function testLeagueFactoryBuildsAuthorizationUrlWithoutNetwork(): void
    {
        $provider = GoogleOAuthProvider::fromLeagueCredentials(
            static fn (): array => [
                'clientId' => 'client-123',
                'clientSecret' => 'client-secret-456',
                'redirectUri' => 'https://cms.example.test/auth/oauth/google/callback',
            ],
        );

        $url = $provider->authorizationUrl('state-xyz');

        self::assertSame('google', $provider->name());
        self::assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $url);
        self::assertStringContainsString('state=state-xyz', $url);
        self::assertStringContainsString('client_id=client-123', $url);
        self::assertStringContainsString(
            'redirect_uri=https%3A%2F%2Fcms.example.test%2Fauth%2Foauth%2Fgoogle%2Fcallback',
            $url,
        );
        self::assertStringContainsString('scope=openid%20email%20profile', $url);
    }

    public function testLeagueFactorySendsPkceChallengeWhenVerifierSupplied(): void
    {
        $provider = GoogleOAuthProvider::fromLeagueCredentials(
            static fn (): array => [
                'clientId' => 'client-123',
                'clientSecret' => 'client-secret-456',
                'redirectUri' => 'https://cms.example.test/auth/oauth/google/callback',
            ],
        );

        $url = $provider->authorizationUrl('state-xyz', 'verifier-value');

        self::assertStringContainsString('code_challenge_method=S256', $url);
        self::assertStringContainsString('code_challenge=', $url);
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
            GoogleOAuthProvider::fromLeagueCredentials($config);
            self::fail('Empty Google OAuth config must be rejected at factory time.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Google OAuth credentials must be configured.', $exception->getMessage());
        }
    }
}
