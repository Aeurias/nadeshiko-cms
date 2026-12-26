<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Public sitemap at GET /sitemap.xml.
 *
 * Lists only public GET pages (signed-in and tool pages are
 * excluded; robots.txt already disallows them). The base URL
 * is deployment configuration (`APP_URL`); the handler is
 * only wired when it is non-empty.
 */
final class SitemapHandler
{
    /**
     * @var list<string>
     */
    private const array PATHS = [
        '/',
        '/connect',
        '/downloads',
        '/features',
        '/commands',
        '/announcements',
        '/privacy',
        '/licence',
        '/boards',
        '/map',
        '/auth/login',
    ];

    public function __construct(
        private readonly string $baseUrl,
    ) {
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $base = rtrim($this->baseUrl, '/');
        $today = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d');
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach (self::PATHS as $path) {
            $loc = htmlspecialchars($base . $path, ENT_QUOTES | ENT_XML1, 'UTF-8');
            $xml .= '  <url><loc>' . $loc . '</loc><lastmod>' . $today . '</lastmod></url>' . "\n";
        }
        $xml .= '</urlset>' . "\n";

        $response->getBody()->write($xml);

        return $response
            ->withHeader('Content-Type', 'application/xml; charset=UTF-8')
            ->withHeader('Cache-Control', 'public, max-age=3600');
    }
}
