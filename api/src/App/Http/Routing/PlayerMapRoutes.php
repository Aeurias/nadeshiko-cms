<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http\Routing;

use App\App\Http\PlayerMapHandler;
use Psr\Container\ContainerInterface;
use Slim\App as SlimApplication;

final class PlayerMapRoutes
{
    /**
     * @param SlimApplication<ContainerInterface|null> $app
     */
    public static function register(SlimApplication $app, ?PlayerMapHandler $playerMap = null): void
    {
        if ($playerMap !== null) {
            $app->get('/map/data.json', $playerMap->data(...));
            $app->get('/map', $playerMap->show(...));
        }
    }
}
