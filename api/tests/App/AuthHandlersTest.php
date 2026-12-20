<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Http\HttpSupport;
use App\App\Routes;
use App\Tests\App\Support\HandlerTestCase;
use Slim\App as SlimApplication;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

final class AuthHandlersTest extends HandlerTestCase
{
    public function testLoginPageRendersThroughInjectedRenderer(): void
    {
        $app = $this->makeApp();

        $response = $this->get($app, '/auth/login');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/html; charset=UTF-8', $response->getHeaderLine('Content-Type'));
        self::assertSame('auth/login.twig', $this->lastTemplate);
        self::assertStringContainsString('PAGE:auth/login.twig', (string) $response->getBody());

        $forgot = $this->get($app, '/auth/password/forgot');
        self::assertSame(200, $forgot->getStatusCode());
        self::assertSame('auth/forgot.twig', $this->lastTemplate);
    }

    public function testDefaultWiringFailsClosedAndHealthzStillOk(): void
    {
        $app = AppFactory::create(new ResponseFactory());
        Routes::register($app);

        $health = $this->get($app, '/healthz');
        self::assertSame(200, $health->getStatusCode());
        self::assertStringContainsString('"status":"ok"', (string) $health->getBody());

        $page = $this->get($app, '/auth/login');
        self::assertSame(503, $page->getStatusCode());
        self::assertStringContainsString('"error":"template_unavailable"', (string) $page->getBody());

        $login = $this->post($app, '/auth/login', [
            'username' => 'PlayerOne',
            'password' => 'correct-horse',
            'cf-turnstile-response' => 'widget-token',
        ]);
        self::assertSame(400, $login->getStatusCode());
        self::assertStringContainsString('"error":"csrf_failed"', (string) $login->getBody());
    }

    public function testUserAgentTruncationIsMultibyteSafe(): void
    {
        $app = $this->makeApp();

        $multibyteUserAgent = str_repeat('a', 254) . 'é' . str_repeat('z', 20);
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/auth/login', [
            'HTTP_USER_AGENT' => $multibyteUserAgent,
        ]);
        $truncated = HttpSupport::userAgent($request);

        self::assertTrue(mb_check_encoding($truncated, 'UTF-8'));
        self::assertLessThanOrEqual(255, mb_strlen($truncated, 'UTF-8'));
        self::assertSame(255, mb_strlen($truncated, 'UTF-8'));
        self::assertStringEndsWith('é', $truncated);

        $invalidRequest = (new ServerRequestFactory())->createServerRequest('POST', '/auth/login', [
            'HTTP_USER_AGENT' => "Browser/\xC3\x28invalid",
        ]);
        self::assertSame('', HttpSupport::userAgent($invalidRequest));

        $created = $this->sessionService->create(9, 'password', userAgent: $multibyteUserAgent);
        self::assertNotNull($created->record->userAgent);
        self::assertTrue(mb_check_encoding($created->record->userAgent, 'UTF-8'));
        self::assertLessThanOrEqual(255, mb_strlen($created->record->userAgent, 'UTF-8'));
        self::assertStringEndsWith('é', $created->record->userAgent);
    }

    public function testAuthPagesReceiveTurnstileSiteKeyFromEnvironment(): void
    {
        $previous = getenv('TURNSTILE_SITE_KEY');
        putenv('TURNSTILE_SITE_KEY=test-site-key');

        try {
            $app = $this->makeApp();
            foreach (['/auth/login' => 'auth/login.twig', '/auth/register' => 'auth/register.twig', '/auth/password/forgot' => 'auth/forgot.twig'] as $path => $template) {
                $response = $this->get($app, $path);
                self::assertSame(200, $response->getStatusCode(), $path);
                self::assertSame($template, $this->lastTemplate);
                self::assertSame('test-site-key', $this->lastPageData['turnstile_site_key'] ?? null, $path);
            }
        } finally {
            if ($previous === false) {
                putenv('TURNSTILE_SITE_KEY');
            } else {
                putenv('TURNSTILE_SITE_KEY=' . $previous);
            }
        }
    }

    public function testConnectPageRendersWithEnvironmentHostAndOmitsWhenUnset(): void
    {
        $previous = getenv('REALMLIST_HOST');

        try {
            putenv('REALMLIST_HOST');
            $app = $this->makeApp();
            $response = $this->get($app, '/connect');
            self::assertSame(200, $response->getStatusCode());
            self::assertSame('connection-guide.twig', $this->lastTemplate);
            self::assertArrayNotHasKey('realmlist_host', $this->lastPageData);

            putenv('REALMLIST_HOST=play.example.com');
            $response = $this->get($app, '/connect');
            self::assertSame(200, $response->getStatusCode());
            self::assertSame('play.example.com', $this->lastPageData['realmlist_host'] ?? null);
        } finally {
            if ($previous === false) {
                putenv('REALMLIST_HOST');
            } else {
                putenv('REALMLIST_HOST=' . $previous);
            }
        }
    }
}
