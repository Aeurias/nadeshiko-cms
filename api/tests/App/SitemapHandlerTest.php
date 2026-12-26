<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Http\SitemapHandler;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

final class SitemapHandlerTest extends TestCase
{
    public function testSitemapListsPublicPagesWithTrimmedBaseUrl(): void
    {
        $handler = new SitemapHandler('https://wow.example.com/');

        $response = $handler->show(
            (new ServerRequestFactory())->createServerRequest('GET', '/sitemap.xml'),
            (new ResponseFactory())->createResponse(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/xml; charset=UTF-8', $response->getHeaderLine('Content-Type'));
        $body = (string) $response->getBody();
        self::assertStringContainsString('<loc>https://wow.example.com/</loc>', $body);
        self::assertStringContainsString('<loc>https://wow.example.com/connect</loc>', $body);
        self::assertStringContainsString('<loc>https://wow.example.com/downloads</loc>', $body);
        self::assertStringContainsString('<loc>https://wow.example.com/features</loc>', $body);
        self::assertStringContainsString('<loc>https://wow.example.com/commands</loc>', $body);
        self::assertStringContainsString('<loc>https://wow.example.com/announcements</loc>', $body);
        self::assertStringContainsString('<loc>https://wow.example.com/privacy</loc>', $body);
        self::assertStringNotContainsString('wow.example.com//', $body);
        self::assertStringNotContainsString('/tools', $body);
        self::assertStringNotContainsString('/admin', $body);
    }
}
