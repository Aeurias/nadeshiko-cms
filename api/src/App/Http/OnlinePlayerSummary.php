<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Characters\RaceClassNames;

/**
 * Names, factions and aggregate counts for the online player rows.
 *
 * The tables cover the 3.3.5a playable races and classes; ids from
 * another build fall back to 'Unknown' or the 'other' faction rather
 * than failing, so a mismatched realm still renders.
 */
final class OnlinePlayerSummary
{
    public static function raceName(int $raceId): string
    {
        return RaceClassNames::raceName($raceId);
    }

    public static function className(int $classId): string
    {
        return RaceClassNames::className($classId);
    }

    public static function faction(int $raceId): string
    {
        return RaceClassNames::faction($raceId);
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
