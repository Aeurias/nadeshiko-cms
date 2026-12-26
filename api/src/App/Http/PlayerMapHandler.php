<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\App\Http\Support\ArmoryVisibilityGate;
use App\Characters\CharacterRepositoryInterface;
use App\Settings\SiteSettingsService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * Public world map at /map.
 *
 * The page is a small shell: tabs, canvas stages and the instance
 * list. Marker data comes from the data() endpoint at
 * /map/data.json, which the client renderer fetches and refreshes
 * in place. Both read the online characters the same way (bots
 * hidden by OnlinePlayerList on the map surface while the Player
 * bots tab hides them there) and share the map visibility gate and
 * the no-store cache header. Lookups are fail-soft and the page
 * waits for the same online-players setting as / and /status.
 */
final class PlayerMapHandler
{
    public function __construct(
        private readonly AuthPageRenderer $pages,
        private readonly ?CharacterRepositoryInterface $characters = null,
        private readonly OnlinePlayerList $players = new OnlinePlayerList(),
        private readonly ?SiteSettingsService $settings = null,
        private readonly PlayerMapMarkers $markers = new PlayerMapMarkers(),
        private readonly ?ProfileSessionResolver $resolver = null,
        ?ArmoryVisibilityGate $gate = null,
    ) {
        $this->visibilityGate = $gate ?? new ArmoryVisibilityGate($resolver, $settings);
    }

    private readonly ArmoryVisibilityGate $visibilityGate;

    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $response = $response->withHeader('Cache-Control', 'private, no-store');
        if (!$this->isVisible($request)) {
            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        $emptyLayers = [];
        foreach (PlayerMapProjection::LAYERS as $index => $name) {
            $emptyLayers[] = ['index' => $index, 'name' => $name, 'count' => 0];
        }

        $data = [
            'layers' => $emptyLayers,
            'instances' => [],
            'online_total' => 0,
            'link_characters' => $this->visibilityGate->canViewArmory($request),
            'link_bots' => $this->visibilityGate->armoryShowsBots(),
        ];

        if ($this->characters !== null && $this->showOnlinePlayers()) {
            try {
                $points = $this->collectPoints($data['link_characters']);
                $data['layers'] = self::layerCounts($points);
                $data['instances'] = $points['instances'];
                $data['online_total'] = $points['online_total'];
                $data['online_limit'] = $points['online_total'];
            } catch (Throwable) {
            }
        }

        return $this->pages->renderPublicPage($request, $response, 'map.twig', $data);
    }

    /**
     * Compact marker data for the client renderer at /map/data.json.
     *
     * Players are encoded as short tuples with race, class and zone
     * names interned into dictionaries, so the payload stays small
     * at several thousand players online. The privacy shaping is
     * the one PlayerMapMarkers::points() applies.
     */
    public function data(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $response = $response->withHeader('Cache-Control', 'private, no-store');
        if (!$this->isVisible($request)) {
            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        $linkCharacters = $this->visibilityGate->canViewArmory($request);
        $payload = [
            'link_characters' => $linkCharacters,
            'link_bots' => $this->visibilityGate->armoryShowsBots(),
            'online_total' => 0,
            'dicts' => ['races' => [], 'classes' => [], 'zones' => []],
            'layers' => [],
            'instances' => [],
        ];

        if ($this->characters !== null && $this->showOnlinePlayers()) {
            try {
                $points = $this->collectPoints($linkCharacters);
                $payload = self::dataPayload($points, $linkCharacters, $payload['link_bots']);
            } catch (Throwable) {
            }
        }

        return HttpSupport::jsonResponse($response, 200, $payload);
    }

    /**
     * @return array{
     *     layers: list<array{index: int, name: string, players: list<array{guid: int, name: string, level: int, race: string, class: string, zone: string, is_bot: bool, faction: string, x: int, y: int}>}>,
     *     instances: list<array{name: string, zone: string, faction: string, is_bot: bool}>,
     *     online_total: int
     * }
     */
    private function collectPoints(bool $linkCharacters): array
    {
        $rows = $this->players->collectAll(
            fn (int $limit, int $offset): array => $this->characters?->listOnline($limit, $offset) ?? [],
            'map',
        );
        $points = $this->markers->points($rows, $linkCharacters);
        $points['online_total'] = count($rows);

        return $points;
    }

    /**
     * @param array{layers: list<array{index: int, name: string, players: list<mixed>}>, instances: list<mixed>, online_total: int} $points
     *
     * @return list<array{index: int, name: string, count: int}>
     */
    private static function layerCounts(array $points): array
    {
        $layers = [];
        foreach ($points['layers'] as $layer) {
            $layers[] = [
                'index' => $layer['index'],
                'name' => $layer['name'],
                'count' => count($layer['players']),
            ];
        }

        return $layers;
    }

    /**
     * @param array{layers: list<array{index: int, name: string, players: list<array{guid: int, name: string, level: int, race: string, class: string, zone: string, is_bot: bool, faction: string, x: int, y: int}>}>, instances: list<array{name: string, zone: string, faction: string, is_bot: bool}>, online_total: int} $points
     *
     * @return array{link_characters: bool, link_bots: bool, online_total: int, dicts: array{races: list<string>, classes: list<string>, zones: list<string>}, layers: list<array{index: int, name: string, count: int, players: list<list<int|string>>}>, instances: list<array{name: string, zone: string, faction: string, is_bot: bool}>}
     */
    private static function dataPayload(array $points, bool $linkCharacters, bool $linkBots): array
    {
        $races = [];
        $raceIds = [];
        $classes = [];
        $classIds = [];
        $zones = [];
        $zoneIds = [];
        $intern = static function (string $value, array &$list, array &$ids): int {
            if (!isset($ids[$value])) {
                $ids[$value] = count($list);
                $list[] = $value;
            }

            return $ids[$value];
        };

        $layers = [];
        foreach ($points['layers'] as $layer) {
            $players = [];
            foreach ($layer['players'] as $player) {
                $players[] = [
                    $player['guid'],
                    $player['x'],
                    $player['y'],
                    $player['faction'] === 'horde' ? 1 : 0,
                    $player['is_bot'] ? 1 : 0,
                    $player['level'],
                    $player['name'],
                    $intern($player['race'], $races, $raceIds),
                    $intern($player['class'], $classes, $classIds),
                    $intern($player['zone'], $zones, $zoneIds),
                ];
            }
            $layers[] = [
                'index' => $layer['index'],
                'name' => $layer['name'],
                'count' => count($players),
                'players' => $players,
            ];
        }

        return [
            'link_characters' => $linkCharacters,
            'link_bots' => $linkBots,
            'online_total' => $points['online_total'],
            'dicts' => ['races' => $races, 'classes' => $classes, 'zones' => $zones],
            'layers' => $layers,
            'instances' => $points['instances'],
        ];
    }

    private function isVisible(ServerRequestInterface $request): bool
    {
        return $this->visibilityGate->canViewMap($request);
    }

    private function showOnlinePlayers(): bool
    {
        if ($this->settings === null) {
            return true;
        }

        try {
            return $this->settings->getBool('realm.show_online_count', true);
        } catch (Throwable) {
            return true;
        }
    }
}
