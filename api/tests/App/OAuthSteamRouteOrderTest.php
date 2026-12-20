<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Http\AuthPageRenderer;
use App\App\Http\OAuthHandler;
use App\App\Http\SteamAuthHandler;
use App\App\Routes;
use App\App\Wiring\RouteHandlers;
use App\Auth\OAuth\OAuthStateService;
use App\Auth\OAuth\SteamOpenIdProvider;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Tests\App\Support\FakeAccountRepository;
use App\Tests\Auth\InMemorySessionRepository;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Slim\App as SlimApplication;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

final class OAuthSteamRouteOrderTest extends TestCase
{
    public function testSteamRoutesAndGenericOAuthRoutesRegisterTogether(): void
    {
        $clock = static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-16 12:00:00 UTC');
        $csrf = new CsrfService(static fn (): string => 'test-app-key');
        $states = new OAuthStateService(static fn (): string => 'test-oauth-state-key', $clock);
        $sessions = new SessionService(new InMemorySessionRepository());
        $identities = new SteamInMemoryOAuthIdentityRepository();
        $pages = new AuthPageRenderer($csrf);

        $oauthHandler = new OAuthHandler(
            [],
            $states,
            $identities,
            new FakeAccountRepository(),
            $sessions,
            $csrf,
            $pages,
        );
        $steamHandler = new SteamAuthHandler(
            new SteamOpenIdProvider(
                'https://cms.example.test',
                'https://cms.example.test/auth/oauth/steam/callback',
                static fn (string $url, array $fields): ?string => null,
            ),
            $states,
            $identities,
            $sessions,
            $pages,
            clock: $clock,
        );

        $app = $this->makeApp($oauthHandler, $steamHandler);

        $response = $app->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/auth/oauth/steam/start'),
        );

        self::assertSame(303, $response->getStatusCode());
        self::assertStringStartsWith(
            SteamOpenIdProvider::OPENID_ENDPOINT . '?',
            $response->getHeaderLine('Location'),
        );
    }

    /**
     * @return SlimApplication<ContainerInterface|null>
     */
    private function makeApp(OAuthHandler $oauthHandler, SteamAuthHandler $steamHandler): SlimApplication
    {
        $app = AppFactory::create(new ResponseFactory());
        Routes::register($app, null, new RouteHandlers(
            oauthHandler: $oauthHandler,
            steamAuth: $steamHandler,
        ));
        $app->addRoutingMiddleware();

        return $app;
    }
}
