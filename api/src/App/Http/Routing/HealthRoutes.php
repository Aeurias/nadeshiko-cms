<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http\Routing;

use App\App\Http\HealthHandler;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App as SlimApplication;

final class HealthRoutes
{
    /**
     * @param SlimApplication<ContainerInterface|null> $app
     */
    public static function register(SlimApplication $app, ?HealthHandler $health): void
    {
        $app->get(
            '/healthz',
            static function (ServerRequestInterface $request, ResponseInterface $response): ResponseInterface {
                $response->getBody()->write(json_encode(['status' => 'ok'], JSON_THROW_ON_ERROR));

                return $response->withHeader('Content-Type', 'application/json');
            },
        );

        // Liveness always answers 200. Readiness fails closed when
        // no handler was wired, so a degraded composition root
        // never reports ready.
        $health ??= new HealthHandler(
            static fn (): bool => false,
            static fn (): bool => false,
        );
        $app->get('/health', $health->liveness(...));
        $app->get('/ready', $health->readiness(...));
    }
}
