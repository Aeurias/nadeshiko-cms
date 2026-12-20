<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth\OAuth;

use App\App\Http\OAuthHandler;
use Slim\Psr7\Factory\ServerRequestFactory;

final class OAuthStartTest extends OAuthHandlerTestCase
{
    public function testStartRedirectsToProviderAndSetsStateCookie(): void
    {
        $this->buildScenario();

        $response = $this->app->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/auth/oauth/google'),
        );

        self::assertSame(303, $response->getStatusCode());
        $location = $response->getHeaderLine('Location');
        self::assertStringStartsWith('https://provider.example/authorize?state=', $location);

        $state = $this->cookieValue($response, OAuthHandler::STATE_COOKIE_NAME);
        self::assertNotNull($state);
        self::assertTrue($this->states->verify($state));
        self::assertStringContainsString('state=' . $state, $location);

        $cookie = $this->cookieHeaderLine($response, OAuthHandler::STATE_COOKIE_NAME);
        self::assertStringContainsString('Path=/', $cookie);
        self::assertStringContainsString('Secure', $cookie);
        self::assertStringContainsString('HttpOnly', $cookie);
        self::assertStringContainsString('SameSite=Lax', $cookie);
        self::assertStringContainsString('Max-Age=600', $cookie);
    }

    public function testStartWithUnknownProviderReturns404Json(): void
    {
        $this->buildScenario();

        $response = $this->app->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/auth/oauth/unknown'),
        );

        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString('"error":"oauth_provider_unavailable"', (string) $response->getBody());
        self::assertSame('', $response->getHeaderLine('Location'));
    }
}
