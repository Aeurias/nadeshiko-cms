<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http\Routing;

use App\App\Http\OAuthHandler;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App as SlimApplication;

final class OAuthRoutes
{
    /**
     * @param SlimApplication<ContainerInterface|null> $app
     */
    public static function register(SlimApplication $app, ?OAuthHandler $oauthHandler): void
    {
        if ($oauthHandler === null) {
            return;
        }

        $app->get(
            '/auth/oauth/{provider}',
            static function (ServerRequestInterface $request, ResponseInterface $response, array $args) use ($oauthHandler): ResponseInterface {
                return $oauthHandler->start((string) ($args['provider'] ?? ''), $request, $response);
            },
        );
        $app->get(
            '/auth/oauth/{provider}/callback',
            static function (ServerRequestInterface $request, ResponseInterface $response, array $args) use ($oauthHandler): ResponseInterface {
                return $oauthHandler->callback((string) ($args['provider'] ?? ''), $request, $response);
            },
        );
        $app->post(
            '/profile/oauth/{provider}/unlink',
            static function (ServerRequestInterface $request, ResponseInterface $response, array $args) use ($oauthHandler): ResponseInterface {
                return $oauthHandler->unlink((string) ($args['provider'] ?? ''), $request, $response);
            },
        );
    }
}
