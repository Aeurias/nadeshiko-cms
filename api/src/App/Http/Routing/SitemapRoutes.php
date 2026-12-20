<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http\Routing;

use App\App\Http\SitemapHandler;
use Psr\Container\ContainerInterface;
use Slim\App as SlimApplication;

final class SitemapRoutes
{
    /**
     * @param SlimApplication<ContainerInterface|null> $app
     */
    public static function register(SlimApplication $app, ?SitemapHandler $sitemap): void
    {
        if ($sitemap !== null) {
            $app->get('/sitemap.xml', $sitemap->show(...));
        }
    }
}
