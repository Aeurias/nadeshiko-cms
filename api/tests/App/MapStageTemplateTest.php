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
 * The stage is a canvas shell: no marker elements or tooltip rows are
 * rendered into the page, whatever the link flags are.
 */
final class MapStageTemplateTest extends TestCase
{
    public function testRendersCanvasShellWithoutMarkerDom(): void
    {
        $html = $this->renderStage(linkCharacters: true, linkBots: false);

        self::assertStringContainsString('class="cms-map__canvas"', $html);
        self::assertStringContainsString('class="cms-map__fallback-img" src="/assets/img/maps/azeroth.webp"', $html);
        self::assertStringContainsString('data-link-characters="1"', $html);
        self::assertStringContainsString('data-link-bots="0"', $html);
        self::assertStringContainsString('data-data-url="/map/data.json"', $html);
        self::assertStringContainsString('data-tab-count="0"', $html);
        self::assertStringContainsString('data-map-zoom="out"', $html);
        self::assertStringContainsString('data-map-zoom="in"', $html);
        self::assertStringContainsString('data-map-zoom="reset"', $html);
        self::assertStringNotContainsString('data-map-zoom="box"', $html);
        self::assertStringContainsString('Players on this map', $html);
        self::assertStringNotContainsString('cms-map__marker', $html);
        self::assertStringNotContainsString('cms-map__tip', $html);
        self::assertStringNotContainsString('openseadragon', $html);
        self::assertStringNotContainsString('onerror=', $html);
    }

    public function testMapPageOmitsTheSubtitleLine(): void
    {
        $view = Twig::create(TemplatesDirectory::path(), [
            'cache' => false,
            'autoescape' => 'html',
        ]);
        $html = $view->render((new ResponseFactory())->createResponse(), 'map.twig', [
            'asset_version' => 'test',
            'layers' => [
                ['index' => 0, 'name' => 'Azeroth', 'count' => 2],
                ['index' => 1, 'name' => 'Outland', 'count' => 0],
                ['index' => 2, 'name' => 'Northrend', 'count' => 0],
            ],
            'instances' => [],
            'online_total' => 2,
            'link_characters' => true,
            'link_bots' => false,
        ])->getBody()->__toString();

        self::assertStringNotContainsString('cms-map__sub', $html);
        self::assertStringNotContainsString('Hover a marker to see who is there', $html);
        self::assertStringContainsString('World Map', $html);
        self::assertStringContainsString('class="cms-map__stage"', $html);
        self::assertSame(3, substr_count($html, 'data-players-list'));
    }

    public function testLinkFlagsFollowTheGate(): void
    {
        $html = $this->renderStage(linkCharacters: false, linkBots: true);

        self::assertStringContainsString('data-link-characters="0"', $html);
        self::assertStringContainsString('data-link-bots="1"', $html);
    }

    public function testAssetVersionCanBeOverriddenByTheDeployment(): void
    {
        $previous = getenv('ASSET_VERSION');
        putenv('ASSET_VERSION=deploy-tag');
        try {
            $view = \App\App\Wiring\ViewWiring::addTo(\Slim\Factory\AppFactory::create(), TemplatesDirectory::path());
            self::assertSame('deploy-tag', $view->getEnvironment()->getGlobals()['asset_version']);
        } finally {
            if ($previous === false) {
                putenv('ASSET_VERSION');
            } else {
                putenv('ASSET_VERSION=' . $previous);
            }
        }
    }

    private function renderStage(bool $linkCharacters, bool $linkBots): string
    {
        $view = Twig::create(TemplatesDirectory::path(), [
            'cache' => false,
            'autoescape' => 'html',
        ]);
        $response = $view->render((new ResponseFactory())->createResponse(), 'map/stage.twig', [
            'layers' => [
                ['index' => 0, 'name' => 'Azeroth', 'count' => 2],
                ['index' => 1, 'name' => 'Outland', 'count' => 0],
                ['index' => 2, 'name' => 'Northrend', 'count' => 5],
            ],
            'link_characters' => $linkCharacters,
            'link_bots' => $linkBots,
        ]);

        return (string) $response->getBody();
    }
}
