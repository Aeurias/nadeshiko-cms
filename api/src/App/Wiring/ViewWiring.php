<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use Psr\Container\ContainerInterface;
use Slim\App as SlimApplication;
use Slim\Views\Twig;
use Slim\Views\TwigMiddleware;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class ViewWiring
{
    /**
     * @param SlimApplication<ContainerInterface|null> $app
     *
     * @return Twig the view, so callers can reach the Twig environment
     *              (the error page handler renders through it)
     */
    public static function addTo(SlimApplication $app, string $templateDirectory): Twig
    {
        $loader = new FilesystemLoader($templateDirectory);

        // A deployment theme overrides templates by relative path
        // without forking the engine: THEME_DIR is searched first.
        $themeDirectory = trim((string) getenv('THEME_DIR'));
        if ($themeDirectory !== '' && is_dir($themeDirectory)) {
            $loader->prependPath($themeDirectory);
        }

        $cacheDirectory = trim((string) getenv('TWIG_CACHE_DIR'));
        $view = new Twig($loader, [
            'cache' => $cacheDirectory !== '' ? $cacheDirectory : false,
            'autoescape' => 'html',
        ]);

        $app->add(TwigMiddleware::create($app, $view));

        // One version for every bundled armory script, from the newest
        // file mtime, so an edited script is never served from cache.
        $scripts = glob(dirname(__DIR__, 3) . '/public/assets/js/*.js');
        $newest = 0;
        foreach ($scripts === false ? [] : $scripts as $script) {
            $newest = max($newest, (int) @filemtime($script));
        }
        $view->getEnvironment()->addGlobal('asset_version', (string) $newest);

        return $view;
    }
}
