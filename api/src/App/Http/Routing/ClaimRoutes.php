<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http\Routing;

use App\App\Http\ClaimHandler;
use Psr\Container\ContainerInterface;
use Slim\App as SlimApplication;

final class ClaimRoutes
{
    /**
     * @param SlimApplication<ContainerInterface|null> $app
     */
    public static function register(SlimApplication $app, ?ClaimHandler $claimHandler): void
    {
        if ($claimHandler !== null) {
            $app->get('/auth/claim', $claimHandler->show(...));
            $app->post('/auth/claim', $claimHandler->submit(...));
        }
    }
}
