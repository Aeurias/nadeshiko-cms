<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http\Routing;

use App\App\Http\StatusHandler;
use App\App\Http\StatusPageHandler;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Container\ContainerInterface;
use Slim\App as SlimApplication;

final class StatusRoutes
{
    /**
     * @param SlimApplication<ContainerInterface|null> $app
     */
    public static function register(
        SlimApplication $app,
        ?StatusHandler $statusHandler,
        ?StatusPageHandler $statusPageHandler = null,
    ): void {
        $statusHandler ??= new StatusHandler(
            null,
            null,
            static fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC')),
        );
        if ($statusPageHandler !== null) {
            $app->get('/status', $statusPageHandler->show(...));
        }
        $app->get('/status.json', $statusHandler->handle(...));
    }
}
