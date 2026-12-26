<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http\Routing;

use App\App\Http\AccessibilityPageHandler;
use App\App\Http\DownloadsHandler;
use App\App\Http\HomeHandler;
use App\App\Http\LicencePageHandler;
use App\App\Http\PrivacyNoticeHandler;
use App\App\Http\ServerCommandsHandler;
use App\App\Http\ServerFeaturesHandler;
use Psr\Container\ContainerInterface;
use Slim\App as SlimApplication;

final class PublicPageRoutes
{
    /**
     * @param SlimApplication<ContainerInterface|null> $app
     */
    public static function register(
        SlimApplication $app,
        ?PrivacyNoticeHandler $privacy,
        ?LicencePageHandler $licence,
        ?HomeHandler $home = null,
        ?DownloadsHandler $downloads = null,
        ?ServerFeaturesHandler $features = null,
        ?ServerCommandsHandler $commands = null,
    ): void {
        if ($home !== null) {
            $app->get('/', $home->show(...));
        }

        if ($privacy !== null) {
            $app->get('/privacy', $privacy->show(...));
        }

        if ($licence !== null) {
            $app->get('/licence', $licence->show(...));
        }

        if ($downloads !== null) {
            $app->get('/downloads', $downloads->show(...));
        }

        if ($features !== null) {
            $app->get('/features', $features->show(...));
        }

        if ($commands !== null) {
            $app->get('/commands', $commands->show(...));
        }
    }
}
