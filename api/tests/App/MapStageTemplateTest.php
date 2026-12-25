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

        self::assertStringContainsString('class="cms-map__pan"', $html);
        self::assertStringContainsString('cms-map__marker--cluster', $html);
        self::assertStringContainsString('data-cluster="0:1"', $html);
        self::assertStringContainsString('class="cms-map__marker-btn"', $html);
        self::assertStringContainsString('aria-expanded="false"', $html);
        self::assertStringContainsString('href="/armory/character/1"', $html);
        self::assertStringNotContainsString('href="/armory/character/2"', $html);
        self::assertStringContainsString('Botty', $html);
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
     * @param list<array{guid: int, name: string, level: int, race: string, class: string, zone: string, is_bot: bool}> $players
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
     * @return array{guid: int, name: string, level: int, race: string, class: string, zone: string, is_bot: bool}
     */
    private function player(int $guid, string $name, bool $isBot): array
    {
        return [
            'guid' => $guid,
            'name' => $name,
            'level' => 42,
            'race' => 'Orc',
            'class' => 'Warrior',
            'zone' => 'Orgrimmar',
            'is_bot' => $isBot,
        ];
    }
}
