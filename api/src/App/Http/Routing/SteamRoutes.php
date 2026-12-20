<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http\Routing;

use App\App\Http\SteamAuthHandler;
use Psr\Container\ContainerInterface;
use Slim\App as SlimApplication;

final class SteamRoutes
{
    /**
     * @param SlimApplication<ContainerInterface|null> $app
     */
    public static function register(SlimApplication $app, ?SteamAuthHandler $steamAuth): void
    {
        if ($steamAuth !== null) {
            $app->get('/auth/oauth/steam/start', $steamAuth->start(...));
            $app->get('/auth/oauth/steam/callback', $steamAuth->callback(...));
        }
    }
}
