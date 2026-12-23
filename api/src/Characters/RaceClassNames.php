<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Characters;

/**
 * The one race and class name table for the whole application.
 *
 * Covers the 3.3.5a playable races and classes, plus Goblin and Worgen
 * so rows from another build still render a name instead of failing.
 * Unknown ids fall back to 'Unknown' (or the 'other' faction).
 */
final class RaceClassNames
{
    /**
     * @var array<int, string>
     */
    public const array RACE_NAMES = [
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
    public const array CLASS_NAMES = [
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

    private const array ALLIANCE_RACES = [1, 3, 4, 7, 11, 12];

    private const array HORDE_RACES = [2, 5, 6, 8, 9, 10];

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
}
