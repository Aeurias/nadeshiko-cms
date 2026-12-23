<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Armory;

/**
 * Assembles the achievements page from the character's earned
 * achievements and the DBC exports: total points, category progress
 * and the earned list with icons, category names and dates.
 */
final class ArmoryAchievements
{
    public function __construct(
        private readonly ArmoryDbc $dbc,
    ) {
    }

    /**
     * @param array<string, int> $earned Achievement id => earned timestamp
     *
     * @return array{
     *     achievements: list<array<string, mixed>>,
     *     categories: list<array<string, mixed>>,
     *     pointsTotal: int,
     *     pointsAvailable: int,
     *     countAvailable: int
     * }
     */
    public function build(array $earned): array
    {
        $spellIcons = [];
        foreach ($this->dbc->rows('SpellIcon_3.3.5_12340.csv', ['id', 'textureFilename']) as $iconRow) {
            $spellIcons[(int) $iconRow['id']] = ArmoryTalents::iconName((string) $iconRow['textureFilename']);
        }

        $categoryNames = [];
        $categoryParents = [];
        foreach ($this->dbc->rows('AchievementCategory_3.3.5_12340.csv', ['id', 'parentId', 'nameLang0']) as $category) {
            $categoryNames[(int) $category['id']] = (string) $category['nameLang0'];
            $categoryParents[(int) $category['id']] = (int) $category['parentId'];
        }

        $achievements = [];
        $totals = [];
        foreach ($this->dbc->rows('Achievement_3.3.5_12340.csv', ['id', 'titleLang0', 'descriptionLang0', 'points', 'category', 'iconId']) as $row) {
            $root = $this->rootCategory((int) $row['category'], $categoryParents);
            $totals[$root] ??= ['earned' => 0, 'total' => 0, 'totalPoints' => 0];
            ++$totals[$root]['total'];
            $totals[$root]['totalPoints'] += (int) $row['points'];

            if (!isset($earned[(string) $row['id']])) {
                continue;
            }
            ++$totals[$root]['earned'];
            $achievements[] = [
                'id' => (int) $row['id'],
                'title' => $row['titleLang0'],
                'description' => $row['descriptionLang0'],
                'points' => (int) $row['points'],
                'earned' => $earned[(string) $row['id']],
                'category' => $categoryNames[$root] ?? '',
                'icon' => $spellIcons[(int) $row['iconId']] ?? '',
            ];
        }
        usort($achievements, static fn (array $a, array $b): int => $b['earned'] <=> $a['earned']);

        $categories = [];
        foreach ($totals as $root => $counts) {
            if ($counts['earned'] === 0) {
                continue;
            }
            $categories[] = [
                'name' => $categoryNames[$root] ?? '',
                'earned' => $counts['earned'],
                'total' => $counts['total'],
                'percent' => (int) round($counts['earned'] * 100 / max(1, $counts['total'])),
            ];
        }
        usort($categories, static fn (array $a, array $b): int => $b['earned'] <=> $a['earned']);

        $earnedTotal = array_sum(array_column($totals, 'earned'));
        $countTotal = array_sum(array_column($totals, 'total'));
        array_unshift($categories, [
            'name' => 'Overall',
            'earned' => $earnedTotal,
            'total' => $countTotal,
            'percent' => (int) round($earnedTotal * 100 / max(1, $countTotal)),
        ]);

        return [
            'achievements' => $achievements,
            'categories' => $categories,
            'pointsTotal' => array_sum(array_column($achievements, 'points')),
            'pointsAvailable' => array_sum(array_column($totals, 'totalPoints')),
            'countAvailable' => array_sum(array_column($totals, 'total')),
        ];
    }

    /**
     * @param array<int, int> $parents
     */
    private function rootCategory(int $id, array $parents): int
    {
        $guard = 0;
        while ($guard < 10 && isset($parents[$id]) && $parents[$id] > 0) {
            $id = $parents[$id];
            ++$guard;
        }

        return $id;
    }
}
