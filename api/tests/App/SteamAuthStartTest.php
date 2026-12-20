<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Http\SteamAuthHandler;
use Slim\Psr7\Factory\ServerRequestFactory;

final class SteamAuthStartTest extends SteamAuthTestCase
{
    public function testStartRedirectsToSteamAndSetsStateCookie(): void
    {
        $this->buildScenario();

        $response = $this->app->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/auth/oauth/steam/start'),
        );

        self::assertSame(303, $response->getStatusCode());
        $location = $response->getHeaderLine('Location');
        self::assertStringStartsWith('https://steamcommunity.com/openid/login?', $location);
        self::assertStringContainsString('openid.mode=checkid_setup', $location);

        $state = $this->cookieValue($response, SteamAuthHandler::STATE_COOKIE_NAME);
        self::assertNotNull($state);
        self::assertTrue($this->states->verify($state));
        self::assertStringContainsString('state=' . $state, urldecode($location));

        $cookie = $this->cookieHeaderLine($response, SteamAuthHandler::STATE_COOKIE_NAME);
        self::assertStringContainsString('Path=/', $cookie);
        self::assertStringContainsString('Secure', $cookie);
        self::assertStringContainsString('HttpOnly', $cookie);
        self::assertStringContainsString('SameSite=Lax', $cookie);
        self::assertStringContainsString('Max-Age=600', $cookie);
    }
}
