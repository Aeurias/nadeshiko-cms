<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Modules;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Gives modules the whole request/response cycle without touching
 * every handler.
 *
 * Events:
 * - request.received (filter on the request): the payload is empty;
 *   return the request, possibly replaced, before routing.
 * - response.ready (filter on the response): the payload holds the
 *   request; return the response, possibly modified.
 */
final class ModuleMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly ModuleRegistry $registry,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $incoming = $this->registry->filter('request.received', $request);
        $request = $incoming instanceof ServerRequestInterface ? $incoming : $request;

        $this->registry->dispatch('request.routed_soon', ['request' => $request]);

        $response = $handler->handle($request);

        $outgoing = $this->registry->filter('response.ready', $response, ['request' => $request]);

        return $outgoing instanceof ResponseInterface ? $outgoing : $response;
    }
}
