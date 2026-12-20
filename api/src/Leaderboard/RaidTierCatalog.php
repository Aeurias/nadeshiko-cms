<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Leaderboard;

/**
 * Verified WotLK raid achievements, shallow tier first.
 *
 * Every id below was checked against the AzerothCore wiki
 * Achievement.dbc content list for version 3.3.5a, which names each
 * achievement id: Naxxramas quarters and Fall of Naxxramas, the
 * Spellweaver's Downfall and Besting the Black Dragonflight lines,
 * Onyxia's Lair (10/25 player), the Ulduar wing achievements (Siege,
 * Antechamber, Keepers, Secrets), the Trial of the Crusader boss
 * victories, and the Icecrown Citadel wing achievements in normal
 * and heroic modes.
 *
 * Boss-kill statistic rows and Ruby Sanctum are omitted: only
 * point-bearing raid achievements are shipped, and no unverified id
 * is guessed. A character reaches a tier when it holds at least one
 * listed achievement from that tier.
 */
final class RaidTierCatalog
{
    /**
     * @var list<array{key: string, name: string, achievementIds: list<int>}>
     */
    public const array TIERS = [
        [
            'key' => 'launch_raids',
            'name' => 'Naxxramas, Eye of Eternity, Obsidian Sanctum and Onyxia',
            'achievementIds' => [
                562, 563, 564, 565, 566, 567, 568, 569,
                572, 573, 574, 575, 576, 577,
                622, 623, 624, 625, 1876, 1877, 4396, 4397,
            ],
        ],
        [
            'key' => 'ulduar',
            'name' => 'Ulduar',
            'achievementIds' => [2886, 2887, 2888, 2889, 2890, 2891, 2894, 2895],
        ],
        [
            'key' => 'trial_of_the_crusader',
            'name' => 'Trial of the Crusader',
            'achievementIds' => [
                4028, 4029, 4030, 4031, 4032, 4033, 4034, 4035,
                4036, 4037, 4038, 4039, 4040, 4041, 4042, 4043,
            ],
        ],
        [
            'key' => 'icecrown_citadel',
            'name' => 'Icecrown Citadel',
            'achievementIds' => [
                4527, 4528, 4529, 4530, 4531, 4532,
                4604, 4605, 4606, 4607, 4608,
                4628, 4629, 4630, 4631, 4636,
                4632, 4633, 4634, 4635, 4637,
            ],
        ],
    ];

    /**
     * @return array<int, int> achievement id mapped to its 1-based tier rank
     */
    public static function tierByAchievementId(): array
    {
        $tierByAchievement = [];
        foreach (self::TIERS as $index => $tier) {
            foreach ($tier['achievementIds'] as $achievementId) {
                $tierByAchievement[$achievementId] = $index + 1;
            }
        }

        return $tierByAchievement;
    }

    public static function nameForRank(int $tierRank): ?string
    {
        foreach (self::TIERS as $index => $tier) {
            if ($index + 1 === $tierRank) {
                return $tier['name'];
            }
        }

        return null;
    }
}
