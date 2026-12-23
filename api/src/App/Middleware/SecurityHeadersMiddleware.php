<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Middleware;

use App\Armory\ArmoryViewerConfig;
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
        // The 3D viewer talks to the model data server: allow its
        // configured origin (see ArmoryViewerConfig).
        $modelOrigin = ArmoryViewerConfig::origin();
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
                "default-src 'self'; script-src 'self' https://challenges.cloudflare.com; style-src 'self' 'unsafe-inline'; img-src 'self' data:; "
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
