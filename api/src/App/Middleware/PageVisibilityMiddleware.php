<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpNotFoundException;

/**
 * Answers 404 for public pages an administrator has switched off.
 *
 * The map is path prefix to enabled. A disabled prefix covers the
 * exact path and everything below it, so /armory also hides
 * /armory/search and /armory/character/{guid}. The 404 goes through
 * the normal error handler, so the visitor sees the styled error page.
 */
final readonly class PageVisibilityMiddleware implements MiddlewareInterface
{
    /**
     * @param array<string, bool> $pages path prefix to enabled, for example ['/boards' => false]
     */
    public function __construct(private array $pages)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();

        foreach ($this->pages as $prefix => $enabled) {
            if ($enabled) {
                continue;
            }

            if ($path === $prefix || str_starts_with($path, rtrim($prefix, '/') . '/')) {
                throw new HttpNotFoundException($request);
            }
        }

        return $handler->handle($request);
    }
}
