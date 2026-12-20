<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth\OAuth;

use App\Auth\OAuth\AuthentikOAuthProvider;
use App\Auth\OAuth\OAuthExchangeException;
use App\Auth\OAuth\OAuthUserProfile;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AuthentikOAuthProviderTest extends TestCase
{
    public function testNameAndAuthorizationUrlPassthrough(): void
    {
        $provider = new AuthentikOAuthProvider(
            static fn (string $state, ?string $codeVerifier = null): string => 'https://authentik.example/authorize?state=' . $state,
            static fn (string $code, ?string $codeVerifier = null): OAuthUserProfile => new OAuthUserProfile('sub-1', 'user@example.com', 'User One'),
        );

        self::assertSame('authentik', $provider->name());
        self::assertStringContainsString('state=state.test', $provider->authorizationUrl('state.test'));
    }

    public function testExchangeCodeDiscoversEndpointsAndReadsUserinfo(): void
    {
        $requests = [];
        $transport = static function (string $url, ?string $body, array $headers) use (&$requests): string {
            $requests[] = [$url, $body, $headers];
            if (str_contains($url, '.well-known/openid-configuration')) {
                return '{"issuer":"https://authentik.example","authorization_endpoint":"https://authentik.example/application/o/app/","token_endpoint":"https://authentik.example/application/o/app/token/","userinfo_endpoint":"https://authentik.example/application/o/app/userinfo/"}';
            }
            if (str_contains($url, '/token/')) {
                return '{"access_token":"at-test","token_type":"Bearer"}';
            }

            return '{"sub":"sub-42","name":"User One","email":"user@example.com"}';
        };
        $provider = AuthentikOAuthProvider::fromCredentials(
            static fn (): array => [
                'issuerUrl' => 'https://authentik.example/',
                'clientId' => 'cid',
                'clientSecret' => 'secret',
                'redirectUri' => 'https://wow.example.com/auth/oauth/authentik/callback',
            ],
            $transport,
        );

        $profile = $provider->exchangeCode('code-abc', 'verifier-value');

        self::assertSame('sub-42', $profile->providerUserId);
        self::assertSame('user@example.com', $profile->email);
        self::assertSame('User One', $profile->displayName);
        self::assertCount(3, $requests);
        self::assertStringContainsString('code_verifier=verifier-value', $requests[1][1] ?? '');
        self::assertSame('Bearer at-test', $requests[2][2]['Authorization'] ?? '');
    }

    public function testExchangeFailureIsScrubbed(): void
    {
        $transport = static function (string $url, ?string $body, array $headers): ?string {
            throw new RuntimeException('secret transport detail');
        };
        $provider = AuthentikOAuthProvider::fromCredentials(
            static fn (): array => [
                'issuerUrl' => 'https://authentik.example',
                'clientId' => 'cid',
                'clientSecret' => 'secret',
                'redirectUri' => 'https://wow.example.com/auth/oauth/authentik/callback',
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

    public function testFromCredentialsBuildsAuthorizationUrlFromDiscovery(): void
    {
        $provider = AuthentikOAuthProvider::fromCredentials(
            static fn (): array => [
                'issuerUrl' => 'https://authentik.example/',
                'clientId' => 'cid',
                'clientSecret' => 'secret',
                'redirectUri' => 'https://wow.example.com/auth/oauth/authentik/callback',
            ],
            static fn (string $url, ?string $body, array $headers): ?string => str_contains($url, 'openid-configuration')
                ? '{"issuer":"https://authentik.example","authorization_endpoint":"https://authentik.example/application/o/app/","token_endpoint":"https://authentik.example/application/o/app/token/","userinfo_endpoint":"https://authentik.example/application/o/app/userinfo/"}'
                : null,
        );

        $url = $provider->authorizationUrl('state.test', 'verifier-value');

        self::assertStringContainsString('authentik.example/application/o/app/', $url);
        self::assertStringContainsString('client_id=cid', $url);
        self::assertStringContainsString('code_challenge_method=S256', $url);
    }

    public function testFromCredentialsRejectsEmptyConfig(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/\A' . preg_quote('Authentik OAuth credentials must be configured.', '/') . '\z/');

        AuthentikOAuthProvider::fromCredentials(
            static fn (): array => ['issuerUrl' => '', 'clientId' => 'cid', 'clientSecret' => 'secret', 'redirectUri' => 'https://wow.example.com/callback'],
            static fn (string $url, ?string $body, array $headers): ?string => null,
        );
    }
}
