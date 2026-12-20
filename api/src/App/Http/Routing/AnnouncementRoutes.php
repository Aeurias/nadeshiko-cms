<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http\Routing;

use App\App\Http\AnnouncementsHandler;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App as SlimApplication;

final class AnnouncementRoutes
{
    /**
     * @param SlimApplication<ContainerInterface|null> $app
     */
    public static function register(SlimApplication $app, ?AnnouncementsHandler $announcements): void
    {
        if ($announcements === null) {
            return;
        }

        $app->get('/announcements', $announcements->list(...));
        $app->get('/changelog', $announcements->changelog(...));
        $app->get(
            '/announcements/{slug}',
            static function (ServerRequestInterface $request, ResponseInterface $response, array $args) use ($announcements): ResponseInterface {
                return $announcements->detail($request, $response, (string) ($args['slug'] ?? ''));
            },
        );
        $app->get('/admin/announcements', $announcements->adminShow(...));
        $app->post('/admin/announcements', $announcements->adminSave(...));
        $app->post('/admin/announcements/delete', $announcements->adminDelete(...));
    }
}
