<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

/**
 * Names, factions and aggregate counts for the online player rows.
 *
 * The tables cover the 3.3.5a playable races and classes; ids from
 * another build fall back to 'Unknown' or the 'other' faction rather
 * than failing, so a mismatched realm still renders.
 */
final class OnlinePlayerSummary
{
    /**
     * @var array<int, string>
     */
    private const RACE_NAMES = [
        1 => 'Human',
        2 => 'Orc',
        3 => 'Dwarf',
        4 => 'Night Elf',
        5 => 'Undead',
        6 => 'Tauren',
        7 => 'Gnome',
        8 => 'Troll',
        9 => 'Goblin',
        10 => 'Blood Elf',
        11 => 'Draenei',
        12 => 'Worgen',
    ];

    /**
     * @var array<int, string>
     */
    private const CLASS_NAMES = [
        1 => 'Warrior',
        2 => 'Paladin',
        3 => 'Hunter',
        4 => 'Rogue',
        5 => 'Priest',
        6 => 'Death Knight',
        7 => 'Shaman',
        8 => 'Mage',
        9 => 'Warlock',
        11 => 'Druid',
    ];

    private const ALLIANCE_RACES = [1, 3, 4, 7, 11, 12];

    private const HORDE_RACES = [2, 5, 6, 8, 9, 10];

    public static function raceName(int $raceId): string
    {
        return self::RACE_NAMES[$raceId] ?? 'Unknown';
    }

    public static function className(int $classId): string
    {
        return self::CLASS_NAMES[$classId] ?? 'Unknown';
    }

    public static function faction(int $raceId): string
    {
        if (in_array($raceId, self::ALLIANCE_RACES, true)) {
            return 'alliance';
        }

        return in_array($raceId, self::HORDE_RACES, true) ? 'horde' : 'other';
    }

    /**
     * Faction split and per-class counts, classes ordered by count.
     *
     * @param list<array{faction: string, class_id: int}> $players
     *
     * @return array{alliance: int, horde: int, classes: list<array{class_id: int, name: string, count: int}>}
     */
    public static function summarise(array $players): array
    {
        $alliance = 0;
        $horde = 0;
        $classCounts = [];
        foreach ($players as $player) {
            if ($player['faction'] === 'alliance') {
                $alliance++;
            } elseif ($player['faction'] === 'horde') {
                $horde++;
            }

            $classId = $player['class_id'];
            $classCounts[$classId] = ($classCounts[$classId] ?? 0) + 1;
        }

        $classes = [];
        foreach ($classCounts as $classId => $count) {
            $classes[] = [
                'class_id' => $classId,
                'name' => self::className($classId),
                'count' => $count,
            ];
        }

        usort(
            $classes,
            static function (array $left, array $right): int {
                $byCount = $right['count'] <=> $left['count'];
                if ($byCount !== 0) {
                    return $byCount;
                }

                return strcmp($left['name'], $right['name']);
            },
        );

        return ['alliance' => $alliance, 'horde' => $horde, 'classes' => $classes];
    }
}
