<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Armory;

use App\App\Http\PlayerMapMarkers;
use PHPUnit\Framework\TestCase;

final class PlayerMapMarkersTest extends TestCase
{
    /**
     * @return array{guid: int, name: string, level: int, class_id: int, class_name: string, race_id: int, race_name: string, faction: string, zone_name: string, map_id: int, x: float, y: float, race_icon: null, class_icon: null}
     */
    private static function player(int $guid, string $name, string $faction, int $mapId = 0, float $x = -360.0, float $y = 10000.0, bool $isBot = false): array
    {
        return [
            'guid' => $guid,
            'name' => $name,
            'level' => 80,
            'class_id' => 1,
            'class_name' => 'Warrior',
            'race_id' => 1,
            'race_name' => 'Human',
            'faction' => $faction,
            'zone_name' => 'Elwynn Forest',
            'map_id' => $mapId,
            'x' => $x,
            'y' => $y,
            'race_icon' => null,
            'class_icon' => null,
            'is_bot' => $isBot,
        ];
    }

    public function testCarriesTheGuidIntoEachMarkerPlayer(): void
    {
        $built = (new PlayerMapMarkers())->build([self::player(16973, 'Khair', 'alliance')]);

        $player = $built['layers'][0]['markers'][0]['players'][0];
        self::assertSame(16973, $player['guid']);
        self::assertSame(501, $player['x']);
        self::assertSame(300, $player['y']);
        self::assertSame('alliance', $player['faction']);
        self::assertSame(['Khair'], $built['layers'][0]['markers'][0]['names']);
    }

    public function testClustersNearbyPlayersAndCountsBothFactions(): void
    {
        $built = (new PlayerMapMarkers())->build([
            self::player(1, 'One', 'alliance', 0, -360.0, 10000.0),
            self::player(2, 'Two', 'horde', 0, -360.0, 10050.0),
            self::player(3, 'Three', 'alliance', 0, 0.0, 0.0),
        ]);

        $markers = $built['layers'][0]['markers'];
        self::assertCount(2, $markers);
        self::assertSame(['One', 'Two'], $markers[0]['names']);
        self::assertSame(1, $markers[0]['alliance']);
        self::assertSame(1, $markers[0]['horde']);
        self::assertSame([1, 2], array_column($markers[0]['players'], 'guid'));
    }

    public function testListsPlayersOnInstancesSeparately(): void
    {
        $built = (new PlayerMapMarkers())->build([self::player(7, 'Seven', 'horde', 33)]);

        self::assertSame([], $built['layers'][0]['markers']);
        self::assertSame([['name' => 'Seven', 'zone' => 'Elwynn Forest', 'faction' => 'horde', 'is_bot' => false]], $built['instances']);
    }

    public function testCountsBotsSoBotOnlyMarkersCanRenderFainter(): void
    {
        $built = (new PlayerMapMarkers())->build([
            self::player(1, 'BotOne', 'alliance', 0, -360.0, 10000.0, true),
            self::player(2, 'BotTwo', 'alliance', 0, -360.0, 10010.0, true),
            self::player(3, 'RealOne', 'horde', 0, 0.0, 0.0, true),
            self::player(4, 'RealTwo', 'horde', 0, 0.0, 10.0),
        ]);

        $markers = $built['layers'][0]['markers'];
        self::assertSame([true, true], array_column($markers[0]['players'], 'is_bot'));
        self::assertSame([true, false], array_column($markers[1]['players'], 'is_bot'));
        self::assertSame(2, $markers[0]['bots']);
        self::assertSame(1, $markers[1]['bots']);
    }

    public function testHidesIdentityWhenArmoryIsGated(): void
    {
        $built = (new PlayerMapMarkers())->build([self::player(16973, 'Khair', 'alliance')], false);

        $player = $built['layers'][0]['markers'][0]['players'][0];
        self::assertSame(0, $player['guid']);
        self::assertSame('Human Warrior', $player['name']);
        self::assertSame(0, $player['level']);
        self::assertSame('', $player['zone']);
        self::assertSame(['Human Warrior'], $built['layers'][0]['markers'][0]['names']);
    }

    public function testPointsStayUnclusteredWithTheSameShaping(): void
    {
        $points = (new PlayerMapMarkers())->points([
            self::player(1, 'One', 'alliance', 0, -360.0, 10000.0, true),
            self::player(2, 'Two', 'horde', 0, -360.0, 10050.0),
            self::player(3, 'Three', 'horde', 33),
        ]);

        self::assertCount(2, $points['layers'][0]['players']);
        self::assertSame(1, $points['layers'][0]['players'][0]['guid']);
        self::assertTrue($points['layers'][0]['players'][0]['is_bot']);
        self::assertSame('Two', $points['layers'][0]['players'][1]['name']);
        self::assertCount(1, $points['instances']);
    }

    public function testPointsHideIdentityWhenArmoryIsGated(): void
    {
        $points = (new PlayerMapMarkers())->points([
            self::player(1, 'BotOne', 'alliance', 0, -360.0, 10000.0, true),
        ], false);

        $player = $points['layers'][0]['players'][0];
        self::assertSame(0, $player['guid']);
        self::assertSame('Human Warrior', $player['name']);
        self::assertSame(0, $player['level']);
        self::assertSame('', $player['zone']);
        self::assertFalse($player['is_bot']);
    }

    public function testSummaryMatchesPointsLayerCountsAndInstances(): void
    {
        $players = [
            self::player(1, 'Azeroth One', 'alliance', 0, -360.0, 10000.0),
            self::player(2, 'Azeroth Two', 'horde', 0, 0.0, 0.0, true),
            self::player(3, 'Outland One', 'alliance', 530, 0.0, 0.0),
            self::player(4, 'Northrend One', 'horde', 571, 0.0, 0.0),
            self::player(5, 'Instance Bot', 'alliance', 33, 0.0, 0.0, true),
            self::player(6, 'Instance Two', 'horde', 33, 0.0, 0.0),
        ];
        $markers = new PlayerMapMarkers();

        $points = $markers->points($players);
        $summary = $markers->summary($players);

        self::assertSame(
            array_map(static fn (array $layer): int => count($layer['players']), $points['layers']),
            array_column($summary['layers'], 'count'),
        );
        self::assertSame($points['instances'], $summary['instances']);
        self::assertSame([2, 1, 1], array_column($summary['layers'], 'count'));
    }

    public function testSummaryHidesInstanceBotFlagWhileGated(): void
    {
        $summary = (new PlayerMapMarkers())->summary([
            self::player(1, 'Botty', 'alliance', 33, 0.0, 0.0, true),
        ], false);

        self::assertSame([0, 0, 0], array_column($summary['layers'], 'count'));
        self::assertSame('Human Warrior', $summary['instances'][0]['name']);
        self::assertFalse($summary['instances'][0]['is_bot']);
    }

    public function testHidesBotMembershipWhenArmoryIsGated(): void
    {
        $built = (new PlayerMapMarkers())->build([
            self::player(1, 'BotOne', 'alliance', 0, -360.0, 10000.0, true),
            self::player(2, 'BotTwo', 'horde', 33, 0.0, 0.0, true),
        ], false);

        $marker = $built['layers'][0]['markers'][0];
        self::assertSame(0, $marker['bots']);
        self::assertFalse($marker['players'][0]['is_bot']);
        self::assertFalse($built['instances'][0]['is_bot']);
    }
}
