<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Http\AuthPageRenderer;
use App\App\Http\SteamSignIn;
use App\Auth\OAuth\OAuthUserProfile;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Tests\Auth\InMemorySessionRepository;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

final class SteamSignInRedirectTest extends TestCase
{
    private const string STEAM_ID = '76561198000000000';

    public function testRestrictedSessionIsSentToTheClaimPage(): void
    {
        $response = $this->signIn(new SteamFakeCmsAccountRepository(false));

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/auth/claim', $response->getHeaderLine('Location'));
    }

    public function testVerifiedSessionIsSentToProfile(): void
    {
        $response = $this->signIn(new SteamFakeCmsAccountRepository(true));

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/profile', $response->getHeaderLine('Location'));
    }

    private function signIn(SteamFakeCmsAccountRepository $cmsAccounts): ResponseInterface
    {
        $clock = static fn (): DateTimeImmutable => new DateTimeImmutable('2026-12-16 12:00:00 UTC');
        $identities = new SteamInMemoryOAuthIdentityRepository();
        $identities->linkAccount('steam', self::STEAM_ID, 42, null);
        $sessions = new SessionService(new InMemorySessionRepository(), $clock);
        $csrf = new CsrfService(static fn (): string => 'test-app-key');
        $pages = new AuthPageRenderer(
            $csrf,
            static fn (string $template, array $data): string => 'PAGE:' . $template,
        );

        $signIn = new SteamSignIn(
            $identities,
            $sessions,
            $pages,
            'test-state-cookie',
            $clock,
            $cmsAccounts,
        );

        $request = (new ServerRequestFactory())->createServerRequest(
            'GET',
            '/auth/oauth/steam/callback',
            ['REMOTE_ADDR' => '127.0.0.1'],
        );

        return $signIn->signIn(
            $request,
            (new ResponseFactory())->createResponse(),
            'steam',
            new OAuthUserProfile(self::STEAM_ID, null, null),
            '127.0.0.1',
        );
    }
}
