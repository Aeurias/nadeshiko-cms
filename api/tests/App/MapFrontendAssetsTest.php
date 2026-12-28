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

/**
 * Contract checks for the world map renderer source, stylesheet and
 * bundled zone names.
 */
final class MapFrontendAssetsTest extends TestCase
{
    public function testMarkerSizesAndInteractionWiringStayPresent(): void
    {
        $bundle = $this->read('public/assets/js/world-map.js');

        self::assertStringContainsString('2.8:4.2', $bundle);
        self::assertStringContainsString('button===1', $bundle);
        self::assertStringContainsString('button===2', $bundle);
        self::assertStringContainsString('contextmenu', $bundle);
        self::assertStringContainsString('zoomFromWheel', $bundle);
        self::assertStringContainsString('cms-map__select', $bundle);
        self::assertStringContainsString('\\xB7 Lvl', $bundle);
    }

    public function testMapStylesKeepHouseScrollbarAndSelectionBox(): void
    {
        $css = $this->read('public/assets/css/map.css');

        self::assertStringContainsString('.cms-map__select {', $css);
        self::assertStringContainsString('pointer-events: none;', $css);
        self::assertStringContainsString('@supports not selector(::-webkit-scrollbar)', $css);
        self::assertStringContainsString('.cms-map__players-list::-webkit-scrollbar-thumb', $css);
        self::assertStringContainsString('min-height: 2rem;', $css);
        self::assertStringContainsString('.cms-map__players[open]::details-content', $css);
        self::assertStringContainsString('flex-direction: column-reverse;', $css);
    }

    public function testMapRefreshAppliesStageFlagsAndUpdatesEmptyInstances(): void
    {
        $bundle = $this->read('public/assets/js/world-map.js');
        self::assertStringContainsString('devicePixelRatio', $bundle);
        self::assertStringContainsString('data-link-characters', $bundle);
        self::assertStringContainsString('data-link-bots', $bundle);
        self::assertStringContainsString('.cms-map__instances', $bundle);

        $template = $this->read('templates/map.twig');
        self::assertStringContainsString('class="cms-map__instances"', $template);
        self::assertStringContainsString('{% if instances is empty %} hidden{% endif %}', $template);
    }

    public function testZoneNamesContainNoStrayBackslashes(): void
    {
        $json = $this->read('public/assets/data/zone-names.json');
        $names = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($names);
        self::assertNotEmpty($names);

        foreach ($names as $id => $name) {
            self::assertStringNotContainsString('\\', (string) $name, 'Zone ' . $id . ' has a backslash.');
        }
    }

    private function read(string $relativePath): string
    {
        $root = dirname(TemplatesDirectory::path());
        $contents = file_get_contents($root . '/' . $relativePath);
        self::assertIsString($contents);

        return $contents;
    }
}
