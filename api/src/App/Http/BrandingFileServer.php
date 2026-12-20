<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Settings\BrandingAssets;
use App\Settings\BrandingFileInspector;
use App\Settings\SiteSettingsService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Serves a stored branding upload at /branding/{kind}.
 *
 * The kind is a closed allowlist and the stored path is checked
 * against the fixed per-kind names, so the route can never read an
 * arbitrary file.
 */
final readonly class BrandingFileServer
{
    public function __construct(
        private SiteSettingsService $settings,
        private BrandingAssets $branding,
    ) {
    }

    /**
     * @param array<string, string> $args
     */
    public function serve(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $kind = $args['kind'] ?? '';
        if (!BrandingAssets::isKind($kind)) {
            return HttpSupport::jsonResponse($response, 404, ['error' => 'not_found']);
        }

        $stored = $this->settings->getPlain(BrandingAssets::settingKey($kind), '') ?? '';
        $path = $this->branding->absolutePath($kind, $stored);
        if ($path === null) {
            return HttpSupport::jsonResponse($response, 404, ['error' => 'not_found']);
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            return HttpSupport::jsonResponse($response, 404, ['error' => 'not_found']);
        }

        $response->getBody()->write($contents);

        return $response
            ->withHeader('Content-Type', BrandingFileInspector::contentType($stored))
            ->withHeader('Content-Length', (string) strlen($contents))
            ->withHeader('Cache-Control', 'no-cache');
    }
}
