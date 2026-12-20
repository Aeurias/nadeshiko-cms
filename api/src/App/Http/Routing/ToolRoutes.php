<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http\Routing;

use App\App\Http\PlayerToolsHandler;
use Psr\Container\ContainerInterface;
use Slim\App as SlimApplication;

final class ToolRoutes
{
    /**
     * @param SlimApplication<ContainerInterface|null> $app
     */
    public static function register(SlimApplication $app, ?PlayerToolsHandler $playerTools): void
    {
        if ($playerTools === null) {
            return;
        }

        $app->get('/tools', $playerTools->show(...));
        $app->post('/tools/unstuck', $playerTools->unstuck(...));
        $app->post('/tools/mail-return', $playerTools->mailReturn(...));
        $app->post('/tools/item-restore', $playerTools->itemRestore(...));
        $app->post('/tools/dump', $playerTools->dump(...));
        $app->get('/tools/rename', $playerTools->show(...));
        $app->post('/tools/rename', $playerTools->rename(...));
        $app->post('/tools/customise', $playerTools->customise(...));
        $app->post('/tools/race-change', $playerTools->raceChange(...));
        $app->post('/tools/deleted-restore', $playerTools->deletedRestore(...));
        $app->get('/tools/history', $playerTools->history(...));
    }
}
