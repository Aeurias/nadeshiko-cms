<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

/**
 * Projects in-game coordinates onto the 966x732 world map stage.
 *
 * The transform matches the classic AzerothCore playermap layout so
 * markers land where the map art expects them: a per-continent scale
 * after a fixed offset, then the axes swapped when placed (the game
 * y axis runs across the image and x down it). Map 530 is split into
 * its Outland, Eversong and Azuremyst parts because each has its own
 * offset. Eversong and Azuremyst belong to the Azeroth sheet, while
 * the Scarlet Enclave (609) shares the Eastern Kingdoms sheet.
 */
final class PlayerMapProjection
{
    public const int STAGE_WIDTH = 966;

    public const int STAGE_HEIGHT = 732;

    /** Layer index per map: 0 Azeroth, 1 Outland, 2 Northrend. */
    public const array LAYERS = ['Azeroth', 'Outland', 'Northrend'];

    /**
     * Project one position, or null when the map is not on a world
     * sheet (instances and battlegrounds).
     *
     * @return null|array{x: int, y: int, layer: int}
     */
    public static function project(int $mapId, float $x, float $y): ?array
    {
        $x = (int) round($x);
        $y = (int) round($y);
        $where530 = 0;

        if ($mapId === 530) {
            if ($y < -1000 && $y > -10000 && $x > 5000) {
                $x -= 10349;
                $y += 6357;
                $where530 = 1;
            } elseif ($y < -7000 && $x < 0) {
                $x += 3961;
                $y += 13931;
                $where530 = 2;
            } else {
                $x -= 3070;
                $y -= 1265;
                $where530 = 3;
            }
        } elseif ($mapId === 609) {
            $x -= 2355;
            $y += 5662;
        }

        if ($where530 === 3) {
            $scale = 0.051446;
        } elseif ($mapId === 571) {
            $scale = 0.050085;
        } else {
            $scale = 0.025140;
        }

        $xpos = (int) round($x * $scale);
        $ypos = (int) round($y * $scale);

        return match (true) {
            $mapId === 530 && $where530 === 1 => ['x' => 858 - $ypos, 'y' => 84 - $xpos, 'layer' => 0],
            $mapId === 530 && $where530 === 2 => ['x' => 103 - $ypos, 'y' => 261 - $xpos, 'layer' => 0],
            $mapId === 530 => ['x' => 684 - $ypos, 'y' => 229 - $xpos, 'layer' => 1],
            $mapId === 571 => ['x' => 505 - $ypos, 'y' => 642 - $xpos, 'layer' => 2],
            $mapId === 609 => ['x' => 896 - $ypos, 'y' => 232 - $xpos, 'layer' => 0],
            $mapId === 1 => ['x' => 194 - $ypos, 'y' => 398 - $xpos, 'layer' => 0],
            $mapId === 0 => ['x' => 752 - $ypos, 'y' => 291 - $xpos, 'layer' => 0],
            default => null,
        };
    }

    /**
     * @param null|array{x: int, y: int, layer: int} $position
     */
    public static function insideStage(?array $position): bool
    {
        if ($position === null) {
            return false;
        }

        return $position['x'] >= 0 && $position['x'] <= self::STAGE_WIDTH
            && $position['y'] >= 0 && $position['y'] <= self::STAGE_HEIGHT;
    }
}
