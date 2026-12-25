<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\Tests\Support\TemplatesDirectory;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Views\Twig;

/**
 * The status page only loads the map viewer assets when the embedded
 * map is actually rendered.
 */
final class StatusMapAssetsTemplateTest extends TestCase
{
    public function testMapAssetsLoadWhenTheEmbeddedMapRenders(): void
    {
        $body = $this->renderStatus(['map' => ['layers' => [['index' => 0, 'name' => 'Azeroth', 'markers' => []]]]]);

        self::assertStringContainsString('/assets/css/map.css', $body);
        self::assertStringContainsString('/assets/js/lib/openseadragon.min.js', $body);
        self::assertStringContainsString('/assets/js/map-viewer.js', $body);
        self::assertStringContainsString('cms-map__stage', $body);
    }

    public function testMapAssetsStayOffTheStatusPageWithoutTheEmbeddedMap(): void
    {
        $body = $this->renderStatus([]);

        self::assertStringNotContainsString('/assets/css/map.css', $body);
        self::assertStringNotContainsString('openseadragon', $body);
        self::assertStringNotContainsString('map-viewer.js', $body);
        self::assertStringNotContainsString('cms-map__stage', $body);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderStatus(array $data): string
    {
        $view = Twig::create(TemplatesDirectory::path(), [
            'cache' => false,
            'autoescape' => 'html',
        ]);
        $response = $view->render(
            (new ResponseFactory())->createResponse(),
            'status.twig',
            $data + ['asset_version' => 'test', 'brand_name' => 'Test Realm'],
        );

        return (string) $response->getBody();
    }
}
