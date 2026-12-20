<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth\OAuth;

use App\Auth\OAuth\DiscordOAuthProvider;
use App\Auth\OAuth\OAuthExchangeException;
use App\Auth\OAuth\OAuthUserProfile;
use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DiscordOAuthProviderTest extends TestCase
{
    public function testNameAndAuthorizationUrlPassthrough(): void
    {
        $provider = new DiscordOAuthProvider(
            static fn (string $state): string => 'https://provider.example/authorize?state=' . $state,
            static fn (string $code): OAuthUserProfile => new OAuthUserProfile('987654321', null, null),
        );

        self::assertSame('discord', $provider->name());
        self::assertSame(
            'https://provider.example/authorize?state=state-xyz',
            $provider->authorizationUrl('state-xyz'),
        );
    }

    public function testExchangeReturnsMappedProfileWithNullEmail(): void
    {
        $seenCode = null;
        $provider = new DiscordOAuthProvider(
            static fn (string $state): string => 'https://provider.example/authorize?state=' . $state,
            static function (string $code) use (&$seenCode): OAuthUserProfile {
                $seenCode = $code;

                return new OAuthUserProfile('987654321', null, '  Wumpus  ');
            },
        );

        $profile = $provider->exchangeCode('code-abc');

        self::assertSame('code-abc', $seenCode);
        self::assertSame('987654321', $profile->providerUserId);
        self::assertNull($profile->email);
        self::assertSame('Wumpus', $profile->displayName);
    }

    public function testExchangeReturnsMappedProfileWithEmail(): void
    {
        $provider = new DiscordOAuthProvider(
            static fn (string $state): string => 'https://provider.example/authorize?state=' . $state,
            static fn (string $code): OAuthUserProfile => new OAuthUserProfile(
                '123456789',
                ' User@Example.com ',
                'Alice Example',
            ),
        );

        $profile = $provider->exchangeCode('code-abc');

        self::assertSame('123456789', $profile->providerUserId);
        self::assertSame('user@example.com', $profile->email);
        self::assertSame('Alice Example', $profile->displayName);
    }

    public function testExchangerFailureBecomesFixedExchangeException(): void
    {
        $provider = new DiscordOAuthProvider(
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
        $provider = DiscordOAuthProvider::fromLeagueCredentials(
            static fn (): array => [
                'clientId' => 'client-123',
                'clientSecret' => 'client-secret-456',
                'redirectUri' => 'https://cms.example.test/auth/oauth/discord/callback',
            ],
        );

        $url = $provider->authorizationUrl('state.test');

        self::assertSame('discord', $provider->name());
        self::assertStringStartsWith('https://discord.com/oauth2/authorize?', $url);
        self::assertStringContainsString('state=state.test', $url);
        self::assertStringContainsString('client_id=client-123', $url);
        self::assertStringContainsString(
            'redirect_uri=https%3A%2F%2Fcms.example.test%2Fauth%2Foauth%2Fdiscord%2Fcallback',
            $url,
        );
        self::assertStringContainsString('scope=identify%20email', $url);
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
            DiscordOAuthProvider::fromLeagueCredentials($config);
            self::fail('Empty Discord OAuth config must be rejected at factory time.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Discord OAuth credentials must be configured.', $exception->getMessage());
        }
    }
}
