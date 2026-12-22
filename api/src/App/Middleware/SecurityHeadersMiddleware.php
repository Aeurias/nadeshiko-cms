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

final class SecurityHeadersMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);

        $connectSrc = "connect-src 'self'";
        // The 3D viewer talks to the model data server: allow the
        // configured origin, and the loopback dev server only in local
        // or dev. Production (or an unset environment) never guesses.
        $modelBase = trim((string) getenv('ARMORY_MODEL_BASE'));
        $modelOrigin = preg_match('#\Ahttps?://[^/\s]+#', $modelBase, $match) === 1 ? $match[0] : '';
        $environment = strtolower(trim((string) getenv('APP_ENV')));
        if ($modelOrigin === '' && ($environment === 'local' || $environment === 'dev')) {
            $modelOrigin = 'http://127.0.0.1:8090';
        }
        if ($modelOrigin !== '') {
            $connectSrc .= ' ' . $modelOrigin;
        }

        $response = $response
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains')
            ->withHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()')
            ->withHeader(
                'Content-Security-Policy',
                // Inline styles are allowed because the layout writes the
                // admin-chosen design tokens and the branding preview as
                // style blocks or attributes; scripts stay self-only.
                "default-src 'self'; script-src 'self' https://challenges.cloudflare.com; style-src 'self' 'unsafe-inline'; img-src 'self' data: https://wow.zamimg.com; "
                . $connectSrc
                . "; frame-src https://challenges.cloudflare.com; object-src 'none'; base-uri 'self'; frame-ancestors 'none'",
            );

        $path = $request->getUri()->getPath();
        if (str_starts_with($path, '/auth') || str_starts_with($path, '/profile')) {
            $response = $response->withHeader('Cache-Control', 'no-store');
        }

        return $response;
    }
}
