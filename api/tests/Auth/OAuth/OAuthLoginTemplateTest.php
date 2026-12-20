<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth\OAuth;

use Slim\Psr7\Factory\ServerRequestFactory;

final class OAuthLoginTemplateTest extends OAuthHandlerTestCase
{
    public function testLoginTemplateRendersOAuthProviderLinksWhenSupplied(): void
    {
        $this->buildScenario();

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/__test/login-with-oauth');
        $response = $this->app->handle($request);

        self::assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();
        self::assertStringContainsString('href="/auth/oauth/google"', $body);
        self::assertStringContainsString('oauth-provider-link', $body);
        self::assertStringContainsString('Continue with Google', $body);
    }

    public function testLoginTemplateOmitsOAuthLinksByDefault(): void
    {
        $this->buildScenario();

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/__test/login-without-oauth');
        $response = $this->app->handle($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringNotContainsString('oauth-provider-link', (string) $response->getBody());
    }
}
