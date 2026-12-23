<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http\Routing;

use App\App\Http\ArmoryCharacterHandler;
use App\App\Http\ArmorySearchHandler;
use App\App\Http\CharacterDetailHandler;
use App\App\Http\GuildViewerHandler;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App as SlimApplication;

final class ArmoryRoutes
{
    /**
     * @param SlimApplication<ContainerInterface|null> $app
     */
    public static function register(
        SlimApplication $app,
        ?CharacterDetailHandler $characterDetail,
        ?GuildViewerHandler $guildViewer,
        ?ArmorySearchHandler $armorySearch,
        ?ArmoryCharacterHandler $armoryCharacter = null,
    ): void {
        if ($armoryCharacter !== null) {
            $app->get(
                '/armory/character/{guid}/talents',
                static fn (ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface => $armoryCharacter->talents($request, $response, (int) ($args['guid'] ?? 0)),
            );
            $app->get(
                '/armory/character/{guid}/achievements',
                static fn (ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface => $armoryCharacter->achievements($request, $response, (int) ($args['guid'] ?? 0)),
            );
            $app->get(
                '/armory/character/{guid}',
                static fn (ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface => $armoryCharacter->character($request, $response, (int) ($args['guid'] ?? 0)),
            );
        } elseif ($characterDetail !== null) {
            $app->get(
                '/armory/character/{guid}',
                static function (ServerRequestInterface $request, ResponseInterface $response, array $args) use ($characterDetail): ResponseInterface {
                    return $characterDetail->show($request, $response, (int) ($args['guid'] ?? 0));
                },
            );
        }

        if ($guildViewer !== null) {
            $app->get(
                '/armory/guild/{guildId}',
                static function (ServerRequestInterface $request, ResponseInterface $response, array $args) use ($guildViewer): ResponseInterface {
                    return $guildViewer->show($request, $response, (int) ($args['guildId'] ?? 0));
                },
            );
        }

        if ($armorySearch !== null) {
            $app->get(
                '/armory/search',
                static function (ServerRequestInterface $request, ResponseInterface $response) use ($armorySearch): ResponseInterface {
                    return array_key_exists('q', $request->getQueryParams())
                        ? $armorySearch->search($request, $response)
                        : $armorySearch->show($request, $response);
                },
            );
        }
    }
}
