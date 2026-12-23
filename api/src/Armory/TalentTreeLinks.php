<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Armory;

/**
 * Connector lines between talent cells, drawn the way the in-game
 * calculator does: sideways between talents of one tier, straight down
 * inside a column, and one corner from the side of the prerequisite into
 * the top of the dependent otherwise.
 *
 * Each link has at most one turn and ends flush on the dependent cell.
 */
final class TalentTreeLinks
{
    /** Cell pitch: a 44 px icon plus the 8 px grid gap. */
    private const int PITCH = 52;

    private const int HALF = 22;

    /**
     * Cell coordinates keyed by talent id.
     *
     * @param list<array<string, mixed>> $trees
     *
     * @return array<int, array{row: int, column: int}>
     */
    public static function cells(array $trees): array
    {
        $cells = [];
        foreach ($trees as $tree) {
            foreach ($tree['spells'] as $spell) {
                $cells[(int) $spell['id']] = ['row' => (int) $spell['tierId'], 'column' => (int) $spell['columnIndex']];
            }
        }

        return $cells;
    }

    /**
     * How many tiers a tree spans.
     *
     * @param list<array<string, mixed>> $talents
     */
    public static function rows(array $talents): int
    {
        $rows = 0;
        foreach ($talents as $talent) {
            $rows = max($rows, (int) $talent['row'] + 1);
        }

        return $rows;
    }

    /**
     * The connector line between two talent cells.
     *
     * @return array{path: string}
     */
    public static function link(int $fromColumn, int $fromRow, int $toColumn, int $toRow): array
    {
        if ($fromRow === $toRow) {
            return ['path' => $fromColumn === $toColumn
                ? self::dot($fromColumn, $fromRow)
                : self::sideways($fromColumn, $fromRow, $toColumn)];
        }

        if ($fromColumn === $toColumn) {
            return ['path' => self::vertical($fromColumn, $fromRow, $toRow)];
        }

        return ['path' => self::corner($fromColumn, $fromRow, $toColumn, $toRow)];
    }

    private static function sideways(int $fromColumn, int $row, int $toColumn): string
    {
        $y = $row * self::PITCH + self::HALF;
        $side = $toColumn > $fromColumn ? 1 : -1;
        $startX = $fromColumn * self::PITCH + self::HALF + $side * self::HALF;
        $edgeX = $toColumn * self::PITCH + self::HALF - $side * self::HALF;

        return sprintf('M%d %d H%d', $startX, $y, $edgeX);
    }

    private static function vertical(int $column, int $fromRow, int $toRow): string
    {
        $x = $column * self::PITCH + self::HALF;
        $side = $toRow > $fromRow ? 1 : -1;
        $startY = $fromRow * self::PITCH + self::HALF + $side * self::HALF;
        $edgeY = $toRow * self::PITCH + self::HALF - $side * self::HALF;

        return sprintf('M%d %d V%d', $x, $startY, $edgeY);
    }

    /**
     * One corner: out of the prerequisite's side at mid-height, then a
     * drop into the dependent's top edge.
     */
    private static function corner(int $fromColumn, int $fromRow, int $toColumn, int $toRow): string
    {
        $side = $toRow > $fromRow ? 1 : -1;
        $startX = $fromColumn * self::PITCH + self::HALF + ($toColumn > $fromColumn ? self::HALF : -self::HALF);
        $laneY = $fromRow * self::PITCH + self::HALF;
        $toX = $toColumn * self::PITCH + self::HALF;
        $edgeY = $toRow * self::PITCH + self::HALF - $side * self::HALF;

        return sprintf('M%d %d H%d V%d', $startX, $laneY, $toX, $edgeY);
    }

    private static function dot(int $column, int $row): string
    {
        return sprintf('M%d %d', $column * self::PITCH + self::HALF, $row * self::PITCH + self::HALF);
    }
}
