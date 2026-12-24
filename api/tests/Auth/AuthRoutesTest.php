<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth;

use App\App\Routes;
use App\Session\CsrfService;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\App as SlimApplication;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use Slim\Views\TwigMiddleware;

final class AuthRoutesTest extends TestCase
{
    public function testHealthRouteIsUntouched(): void
    {
        $app = $this->makeZeroArgApp();

        $response = $app->handle((new ServerRequestFactory())->createServerRequest('GET', '/healthz'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertStringContainsString('"status":"ok"', (string) $response->getBody());
    }

    public function testLoginPageRendersFormAndSetsPreAuthCookie(): void
    {
        $app = $this->makeZeroArgApp();

        $response = $app->handle((new ServerRequestFactory())->createServerRequest('GET', '/auth/login'));

        self::assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();
        self::assertStringContainsString('<form', $body);
        self::assertStringContainsString('name="_csrf"', $body);
        self::assertStringContainsString('name="username"', $body);
        self::assertStringContainsString('/assets/js/pre-auth-csrf.js', $body);

        $cookie = $response->getHeaderLine('Set-Cookie');
        self::assertStringContainsString('__Host-wow-csrf=', $cookie);
        self::assertStringContainsString('Path=/', $cookie);
        self::assertStringContainsString('Secure', $cookie);
        self::assertStringNotContainsString('HttpOnly', $cookie);
        self::assertStringContainsString('SameSite=Lax', $cookie);
    }

    public function testLoginPostWithoutCsrfFails(): void
    {
        $app = $this->makeZeroArgApp();

        $response = $this->post($app, '/auth/login', [
            'username' => 'PlayerOne',
            'password' => 'correct-horse',
            'cf-turnstile-response' => 'widget-token',
        ]);

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"csrf_failed"', (string) $response->getBody());
    }

    public function testLoginPostWithValidCsrfFailsTurnstileInZeroArgWiring(): void
    {
        $app = $this->makeZeroArgApp();
        [$csrfToken, $csrfCookie] = $this->preAuthPairFromLoginPage($app);

        $response = $this->post($app, '/auth/login', [
            'username' => 'PlayerOne',
            'password' => 'correct-horse',
            'cf-turnstile-response' => 'widget-token',
            '_csrf' => $csrfToken,
        ], [CsrfService::COOKIE_NAME => $csrfCookie]);

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"verification_failed"', (string) $response->getBody());
    }

    public function testLogoutPostWithValidCsrfReturnsOk(): void
    {
        $app = $this->makeZeroArgApp();
        [$csrfToken, $csrfCookie] = $this->preAuthPairFromLoginPage($app);

        $response = $this->post(
            $app,
            '/auth/logout',
            ['_csrf' => $csrfToken],
            [CsrfService::COOKIE_NAME => $csrfCookie],
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"status":"ok"', (string) $response->getBody());
    }

    public function testLogoutPostWithoutCsrfFails(): void
    {
        $app = $this->makeZeroArgApp();

        $response = $this->post($app, '/auth/logout', []);

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"csrf_failed"', (string) $response->getBody());
    }

    /**
     * @return SlimApplication<ContainerInterface|null>
     */
    private function makeZeroArgApp(): SlimApplication
    {
        $app = AppFactory::create(new ResponseFactory());

        $twigView = Twig::create($this->templatesPath(), [
            'cache' => false,
            'autoescape' => 'html',
        ]);
        $app->add(TwigMiddleware::create($app, $twigView));

        Routes::register($app);
        $app->addRoutingMiddleware();

        return $app;
    }

    private function templatesPath(): string
    {
        $candidates = [
            dirname(__DIR__, 2) . '/templates',
            dirname(__DIR__, 3) . '/templates',
        ];

        foreach ($candidates as $candidate) {
            if (is_file($candidate . '/auth/login.twig')) {
                return $candidate;
            }
        }

        return $candidates[0];
    }

    /**
     * @param SlimApplication<ContainerInterface|null> $app
     * @return array{0: string, 1: string}
     */
    private function preAuthPairFromLoginPage(SlimApplication $app): array
    {
        $response = $app->handle((new ServerRequestFactory())->createServerRequest('GET', '/auth/login'));
        self::assertSame(200, $response->getStatusCode());

        $body = (string) $response->getBody();
        self::assertSame(1, preg_match('/name="_csrf" value="([^"]+)"/', $body, $matches));
        $token = $matches[1];

        $cookie = $response->getHeaderLine('Set-Cookie');
        $firstPart = explode(';', $cookie)[0];
        $prefix = CsrfService::COOKIE_NAME . '=';
        self::assertStringStartsWith($prefix, $firstPart);
        $cookieValue = substr($firstPart, strlen($prefix));

        return [$token, $cookieValue];
    }

    /**
     * @param SlimApplication<ContainerInterface|null> $app
     * @param array<string, mixed> $body
     * @param array<string, string> $cookies
     */
    private function post(
        SlimApplication $app,
        string $path,
        array $body = [],
        array $cookies = [],
    ): ResponseInterface {
        $request = (new ServerRequestFactory())->createServerRequest('POST', $path, [
                'REMOTE_ADDR' => '127.0.0.1',
            ])
            ->withParsedBody($body)
            ->withCookieParams($cookies);

        return $app->handle($request);
    }
}
