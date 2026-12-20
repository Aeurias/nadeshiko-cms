<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Http\HealthHandler;
use App\App\Routes;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

final class HealthHandlerTest extends TestCase
{
    public function testLivenessAlwaysAnswersOk(): void
    {
        $handler = new HealthHandler(
            static fn (): bool => false,
            static fn (): bool => false,
        );

        $response = $handler->liveness(
            (new ServerRequestFactory())->createServerRequest('GET', '/health'),
            (new ResponseFactory())->createResponse(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('{"status":"ok"}', (string) $response->getBody());
    }

    public function testLivenessAnswersOkEvenWhenProbesThrow(): void
    {
        $handler = new HealthHandler(
            static function (): bool {
                throw new RuntimeException('database unavailable');
            },
            static function (): bool {
                throw new RuntimeException('database unavailable');
            },
        );

        $response = $handler->liveness(
            (new ServerRequestFactory())->createServerRequest('GET', '/health'),
            (new ResponseFactory())->createResponse(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"status":"ok"}', (string) $response->getBody());
    }

    public function testReadinessAnswersReadyWhenBothProbesPass(): void
    {
        $handler = new HealthHandler(
            static fn (): bool => true,
            static fn (): bool => true,
        );

        $response = $handler->readiness(
            (new ServerRequestFactory())->createServerRequest('GET', '/ready'),
            (new ResponseFactory())->createResponse(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('{"status":"ready"}', (string) $response->getBody());
    }

    public function testReadinessAnswersNotReadyWhenCmsProbeFails(): void
    {
        $handler = new HealthHandler(
            static fn (): bool => false,
            static fn (): bool => true,
        );

        $response = $handler->readiness(
            (new ServerRequestFactory())->createServerRequest('GET', '/ready'),
            (new ResponseFactory())->createResponse(),
        );

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('{"status":"not_ready"}', (string) $response->getBody());
    }

    public function testReadinessAnswersNotReadyWhenMigrationsProbeFails(): void
    {
        $handler = new HealthHandler(
            static fn (): bool => true,
            static fn (): bool => false,
        );

        $response = $handler->readiness(
            (new ServerRequestFactory())->createServerRequest('GET', '/ready'),
            (new ResponseFactory())->createResponse(),
        );

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('{"status":"not_ready"}', (string) $response->getBody());
    }

    public function testReadinessAnswersNotReadyWhenCmsProbeThrows(): void
    {
        $handler = new HealthHandler(
            static function (): bool {
                throw new RuntimeException('connection refused');
            },
            static fn (): bool => true,
        );

        $response = $handler->readiness(
            (new ServerRequestFactory())->createServerRequest('GET', '/ready'),
            (new ResponseFactory())->createResponse(),
        );

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('{"status":"not_ready"}', (string) $response->getBody());
    }

    public function testReadinessAnswersNotReadyWhenMigrationsProbeThrows(): void
    {
        $handler = new HealthHandler(
            static fn (): bool => true,
            static function (): bool {
                throw new RuntimeException('query failed');
            },
        );

        $response = $handler->readiness(
            (new ServerRequestFactory())->createServerRequest('GET', '/ready'),
            (new ResponseFactory())->createResponse(),
        );

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('{"status":"not_ready"}', (string) $response->getBody());
    }

    public function testRoutesRegisterHealthEndpointsWithFailClosedDefaults(): void
    {
        $app = AppFactory::create(new ResponseFactory());
        Routes::register($app);
        $app->addRoutingMiddleware();

        $liveness = $app->handle((new ServerRequestFactory())->createServerRequest('GET', '/health'));
        self::assertSame(200, $liveness->getStatusCode());
        self::assertSame('{"status":"ok"}', (string) $liveness->getBody());

        $readiness = $app->handle((new ServerRequestFactory())->createServerRequest('GET', '/ready'));
        self::assertSame(503, $readiness->getStatusCode());
        self::assertSame('{"status":"not_ready"}', (string) $readiness->getBody());
    }
}
