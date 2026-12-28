<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

/**
 * Turns the mapped online rows into per-layer map markers.
 *
 * Rows keep the zone, class and faction names the online list
 * already resolves. Players on instance maps have no world sheet
 * position and are listed separately by their zone. Markers within
 * three pixels of each other are clustered so a crowded city reads as
 * one dot with every name in its tooltip.
 */
final class PlayerMapMarkers
{
    private const int CLUSTER_RADIUS = 3;

    /**
     * @param list<array{guid: int, name: string, level: int, class_id: int, class_name: string, race_id: int, race_name: string, faction: string, zone_name: ?string, map_id: ?int, x: ?float, y: ?float, race_icon: ?string, class_icon: ?string, is_bot?: bool}> $players
     *
     * @return array{
     *     layers: list<array{index: int, name: string, markers: list<array{x: int, y: int, names: list<string>, players: list<array{guid: int, name: string, level: int, race: string, class: string, zone: string, is_bot: bool, faction: string, x: int, y: int}>, alliance: int, horde: int, bots: int}>}>,
     *     instances: list<array{name: string, zone: string, faction: string, is_bot: bool}>
     * }
     */
    public function build(array $players, bool $linkCharacters = true): array
    {
        $points = $this->points($players, $linkCharacters);
        $instances = $points['instances'];

        $layers = [];
        foreach ($points['layers'] as $layer) {
            $layers[] = [
                'index' => $layer['index'],
                'name' => $layer['name'],
                'markers' => $this->cluster($layer['players']),
            ];
        }

        return ['layers' => $layers, 'instances' => $instances];
    }

    /**
     * The unclustered shaped points per layer for the client renderer.
     *
     * The privacy shaping matches build() exactly: while the armory
     * is gated, names collapse to race and class and levels and
     * zones are blanked. The bot flag still ships so bot markers
     * render smaller; bot labels are withheld client-side while
     * identities are hidden.
     *
     * @param list<array{guid: int, name: string, level: int, class_id: int, class_name: string, race_id: int, race_name: string, faction: string, zone_name: ?string, map_id: ?int, x: ?float, y: ?float, race_icon: ?string, class_icon: ?string, is_bot?: bool}> $players
     *
     * @return array{
     *     layers: list<array{index: int, name: string, players: list<array{guid: int, name: string, level: int, race: string, class: string, zone: string, is_bot: bool, faction: string, x: int, y: int}>}>,
     *     instances: list<array{name: string, zone: string, faction: string, is_bot: bool}>
     * }
     */
    public function points(array $players, bool $linkCharacters = true): array
    {
        $byLayer = [];
        $instances = [];
        foreach ($players as $player) {
            $position = $player['map_id'] === null || $player['x'] === null || $player['y'] === null
                ? null
                : PlayerMapProjection::project($player['map_id'], $player['x'], $player['y']);

            if ($position === null) {
                if ($player['map_id'] !== null) {
                    $instances[] = [
                        'name' => $linkCharacters ? $player['name'] : $player['race_name'] . ' ' . $player['class_name'],
                        'zone' => $player['zone_name'] ?? 'Unknown zone',
                        'faction' => $player['faction'],
                        'is_bot' => $player['is_bot'] ?? false,
                    ];
                }

                continue;
            }

            $byLayer[$position['layer']][] = $this->shapePlayer($player, $linkCharacters, $position);
        }

        $layers = [];
        foreach (PlayerMapProjection::LAYERS as $index => $name) {
            $layers[] = [
                'index' => $index,
                'name' => $name,
                'players' => $byLayer[$index] ?? [],
            ];
        }

        usort(
            $instances,
            static fn (array $left, array $right): int => strcmp($left['zone'] . $left['name'], $right['zone'] . $right['name']),
        );

        return ['layers' => $layers, 'instances' => $instances];
    }

    /**
     * Layer counts and instance rows without shaping every marker, for
     * the page shell that only needs the initial tab counts.
     *
     * @param list<array{guid: int, name: string, level: int, class_id: int, class_name: string, race_id: int, race_name: string, faction: string, zone_name: ?string, map_id: ?int, x: ?float, y: ?float, race_icon: ?string, class_icon: ?string, is_bot?: bool}> $players
     *
     * @return array{layers: list<array{index: int, name: string, count: int}>, instances: list<array{name: string, zone: string, faction: string, is_bot: bool}>}
     */
    public function summary(array $players, bool $linkCharacters = true): array
    {
        $counts = [];
        $instances = [];
        foreach ($players as $player) {
            $position = $player['map_id'] === null || $player['x'] === null || $player['y'] === null
                ? null
                : PlayerMapProjection::project($player['map_id'], $player['x'], $player['y']);

            if ($position === null) {
                if ($player['map_id'] !== null) {
                    $instances[] = $this->instanceRow($player, $linkCharacters);
                }

                continue;
            }

            $counts[$position['layer']] = ($counts[$position['layer']] ?? 0) + 1;
        }

        $layers = [];
        foreach (PlayerMapProjection::LAYERS as $index => $name) {
            $layers[] = ['index' => $index, 'name' => $name, 'count' => $counts[$index] ?? 0];
        }

        usort(
            $instances,
            static fn (array $left, array $right): int => strcmp($left['zone'] . $left['name'], $right['zone'] . $right['name']),
        );

        return ['layers' => $layers, 'instances' => $instances];
    }

    /**
     * @param array{guid: int, name: string, level: int, class_id: int, class_name: string, race_id: int, race_name: string, faction: string, zone_name: ?string, map_id: ?int, x: ?float, y: ?float, race_icon: ?string, class_icon: ?string, is_bot?: bool} $player
     *
     * @return array{name: string, zone: string, faction: string, is_bot: bool}
     */
    private function instanceRow(array $player, bool $linkCharacters): array
    {
        return [
            'name' => $linkCharacters ? $player['name'] : $player['race_name'] . ' ' . $player['class_name'],
            'zone' => $player['zone_name'] ?? 'Unknown zone',
            'faction' => $player['faction'],
            'is_bot' => $player['is_bot'] ?? false,
        ];
    }

    /**
     * @param array{guid: int, name: string, level: int, class_id: int, class_name: string, race_id: int, race_name: string, faction: string, zone_name: ?string, map_id: ?int, x: ?float, y: ?float, race_icon: ?string, class_icon: ?string, is_bot?: bool} $player
     * @param array{x: int, y: int, layer: int} $position
     *
     * @return array{guid: int, name: string, level: int, race: string, class: string, zone: string, is_bot: bool, faction: string, x: int, y: int}
     */
    private function shapePlayer(array $player, bool $linkCharacters, array $position): array
    {
        return [
            'guid' => $linkCharacters ? $player['guid'] : 0,
            'name' => $linkCharacters ? $player['name'] : $player['race_name'] . ' ' . $player['class_name'],
            'level' => $linkCharacters ? $player['level'] : 0,
            'race' => $player['race_name'],
            'class' => $player['class_name'],
            'zone' => $linkCharacters ? ($player['zone_name'] ?? 'Unknown zone') : '',
            'faction' => $player['faction'],
            // The bot flag always ships: it drives the smaller
            // bot marker size only. Bot labels stay hidden
            // client-side while names are behind the armory gate.
            'is_bot' => $player['is_bot'] ?? false,
            'x' => $position['x'],
            'y' => $position['y'],
        ];
    }

    /**
     * @param list<array{x: int, y: int, guid: int, name: string, level: int, race: string, class: string, zone: string, faction: string, is_bot: bool}> $points
     *
     * @return list<array{x: int, y: int, names: list<string>, players: list<array{guid: int, name: string, level: int, race: string, class: string, zone: string, is_bot: bool, faction: string, x: int, y: int}>, alliance: int, horde: int, bots: int}>
     */
    private function cluster(array $points): array
    {
        $clusters = [];
        foreach ($points as $point) {
            $player = [
                'guid' => $point['guid'],
                'name' => $point['name'],
                'level' => $point['level'],
                'race' => $point['race'],
                'class' => $point['class'],
                'zone' => $point['zone'],
                'is_bot' => $point['is_bot'],
                'faction' => $point['faction'],
                'x' => $point['x'],
                'y' => $point['y'],
            ];
            $joined = false;
            foreach ($clusters as $index => $cluster) {
                if (abs($cluster['x'] - $point['x']) <= self::CLUSTER_RADIUS
                    && abs($cluster['y'] - $point['y']) <= self::CLUSTER_RADIUS) {
                    $clusters[$index]['names'][] = $point['name'];
                    $clusters[$index]['players'][] = $player;
                    $clusters[$index]['alliance'] += $point['faction'] === 'alliance' ? 1 : 0;
                    $clusters[$index]['horde'] += $point['faction'] === 'horde' ? 1 : 0;
                    $clusters[$index]['bots'] += $point['is_bot'] ? 1 : 0;
                    $joined = true;
                    break;
                }
            }

            if (!$joined) {
                $clusters[] = [
                    'x' => $point['x'],
                    'y' => $point['y'],
                    'names' => [$point['name']],
                    'players' => [$player],
                    'alliance' => $point['faction'] === 'alliance' ? 1 : 0,
                    'horde' => $point['faction'] === 'horde' ? 1 : 0,
                    'bots' => $point['is_bot'] ? 1 : 0,
                ];
            }
        }

        return $clusters;
    }
}
