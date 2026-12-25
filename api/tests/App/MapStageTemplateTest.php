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

final class MapStageTemplateTest extends TestCase
{
    public function testClusterRendersToggleButtonWithSelectableRows(): void
    {
        $html = $this->renderStage([
            $this->marker([
                $this->player(1, 'Astro', false),
                $this->player(2, 'Botty', true),
            ]),
        ], linkCharacters: true, linkBots: false);

        self::assertStringContainsString('class="cms-map__viewer"', $html);
        self::assertStringContainsString('cms-map__marker--cluster', $html);
        self::assertStringContainsString('data-fx="0.10352"', $html);
        self::assertStringContainsString('data-fy="0.163934"', $html);
        self::assertStringContainsString('data-cluster="0:1"', $html);
        self::assertStringContainsString('class="cms-map__marker-btn"', $html);
        self::assertStringContainsString('aria-expanded="false"', $html);
        self::assertStringContainsString('href="/armory/character/1"', $html);
        self::assertStringNotContainsString('href="/armory/character/2"', $html);
        self::assertStringContainsString('Botty', $html);
    }

    public function testClusterRendersHiddenMemberMarkersAtTheirOwnPositions(): void
    {
        $html = $this->renderStage([
            $this->marker([
                $this->player(1, 'Astro', false, 100, 120, 'alliance'),
                $this->player(2, 'Botty', true, 103, 122, 'horde'),
            ]),
        ], linkCharacters: true, linkBots: false);

        self::assertStringContainsString('cms-map__marker--member', $html);
        self::assertSame(2, substr_count($html, 'data-member-of="0:1"'));
        self::assertStringContainsString('data-guid="1"', $html);
        self::assertStringContainsString('data-guid="2"', $html);
        self::assertStringContainsString('data-fx="0.106625" data-fy="0.166667"', $html);
        self::assertStringContainsString('cms-map__marker--member cms-map__marker--horde cms-map__marker--bot', $html);
        self::assertStringContainsString('href="/armory/character/1"', $html);
        self::assertStringNotContainsString('href="/armory/character/2"', $html);
        self::assertStringContainsString('data-name="Astro"', $html);
        self::assertStringContainsString('data-meta="Level 42 · Orc Warrior · Orgrimmar"', $html);
        self::assertSame(1, substr_count($html, 'class="cms-map__tip"'));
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

    public function testClusterRowsLinkBotsWhenTheArmoryShowsThem(): void
    {
        $html = $this->renderStage([
            $this->marker([
                $this->player(1, 'Astro', false),
                $this->player(2, 'Botty', true),
            ]),
        ], linkCharacters: true, linkBots: true);

        self::assertStringContainsString('href="/armory/character/2"', $html);
    }

    public function testSingleMarkerKeepsTheDirectArmoryLink(): void
    {
        $html = $this->renderStage([
            $this->marker([$this->player(7, 'Solo', false)]),
        ], linkCharacters: true, linkBots: false);

        self::assertStringContainsString('href="/armory/character/7"', $html);
        self::assertSame(1, substr_count($html, 'href="/armory/character/7"'));
        self::assertStringNotContainsString('cms-map__marker-btn', $html);
    }

    public function testSingleBotMarkerStaysUnlinkedWhileTheArmoryHidesBots(): void
    {
        $html = $this->renderStage([
            $this->marker([$this->player(2, 'Botty', true)]),
        ], linkCharacters: true, linkBots: false);

        self::assertStringNotContainsString('href="/armory/character/2"', $html);
        self::assertStringContainsString('tabindex="0"', $html);
    }

    public function testGatedMarkersRenderNoToggleAndNoNames(): void
    {
        $html = $this->renderStage([
            $this->marker([
                $this->player(1, 'Astro', false),
                $this->player(2, 'Botty', true),
            ]),
        ], linkCharacters: false, linkBots: false);

        self::assertStringNotContainsString('cms-map__marker-btn', $html);
        self::assertStringNotContainsString('<strong class="cms-map__tip-name">Astro</strong>', $html);
        self::assertStringNotContainsString('data-name="Astro"', $html);
        self::assertStringContainsString('Orc Warrior', $html);
    }

    /**
     * @param list<array<string, mixed>> $markers
     */
    private function renderStage(array $markers, bool $linkCharacters, bool $linkBots): string
    {
        $view = Twig::create(TemplatesDirectory::path(), [
            'cache' => false,
            'autoescape' => 'html',
        ]);
        $response = $view->render((new ResponseFactory())->createResponse(), 'map/stage.twig', [
            'layers' => [['index' => 0, 'name' => 'Azeroth', 'markers' => $markers]],
            'link_characters' => $linkCharacters,
            'link_bots' => $linkBots,
        ]);

        return (string) $response->getBody();
    }

    /**
     * @param list<array{guid: int, name: string, level: int, race: string, class: string, zone: string, is_bot: bool, faction: string, x: int, y: int}> $players
     *
     * @return array<string, mixed>
     */
    private function marker(array $players): array
    {
        return [
            'x' => 100,
            'y' => 120,
            'names' => array_column($players, 'name'),
            'players' => $players,
            'alliance' => 0,
            'horde' => count($players),
            'bots' => count(array_filter($players, static fn (array $player): bool => $player['is_bot'])),
        ];
    }

    /**
     * @return array{guid: int, name: string, level: int, race: string, class: string, zone: string, is_bot: bool, faction: string, x: int, y: int}
     */
    private function player(int $guid, string $name, bool $isBot, int $x = 100, int $y = 120, string $faction = 'horde'): array
    {
        return [
            'guid' => $guid,
            'name' => $name,
            'level' => 42,
            'race' => 'Orc',
            'class' => 'Warrior',
            'zone' => 'Orgrimmar',
            'is_bot' => $isBot,
            'faction' => $faction,
            'x' => $x,
            'y' => $y,
        ];
    }
}
