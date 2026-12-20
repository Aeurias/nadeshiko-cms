<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Middleware\SecurityHeadersMiddleware;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

final class SecurityHeadersMiddlewareTest extends TestCase
{
    public function testAuthRequestCarriesAllSecurityHeaders(): void
    {
        $response = $this->processRequest('/auth/login');

        self::assertSame('max-age=31536000; includeSubDomains', $response->getHeaderLine('Strict-Transport-Security'));
        self::assertSame('camera=(), microphone=(), geolocation=()', $response->getHeaderLine('Permissions-Policy'));
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        self::assertStringContainsString('default-src', $response->getHeaderLine('Content-Security-Policy'));
    }

    public function testProfileRequestCarriesNoStore(): void
    {
        $response = $this->processRequest('/profile/sessions');

        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
    }

    public function testNormalRequestCarriesTransportAndPermissionsHeaders(): void
    {
        $response = $this->processRequest('/');

        self::assertSame('max-age=31536000; includeSubDomains', $response->getHeaderLine('Strict-Transport-Security'));
        self::assertSame('camera=(), microphone=(), geolocation=()', $response->getHeaderLine('Permissions-Policy'));
        self::assertSame('', $response->getHeaderLine('Cache-Control'));
    }

    private function processRequest(string $path): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', $path);
        $handler = new class () implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return (new ResponseFactory())->createResponse(200);
            }
        };

        return (new SecurityHeadersMiddleware())->process($request, $handler);
    }
}
