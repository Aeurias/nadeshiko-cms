<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Leaderboard;

use PDO;

/**
 * Reads the deepest raid tier per character in one query.
 *
 * Only the shipped tier mapping is selected, and a character keeps the
 * first seen account, name and guild row while its tier and earliest
 * date are merged, so the result matches the grouped SQL row order.
 */
final class RaidProgressReader
{
    public function __construct(
        private readonly PDO $charactersPdo,
    ) {
    }

    /**
     * @return array<int, RaidProgressRecord>
     */
    public function readAll(): array
    {
        $tierByAchievement = RaidTierCatalog::tierByAchievementId();
        $achievementIds = array_keys($tierByAchievement);
        $placeholders = implode(',', array_fill(0, count($achievementIds), '?'));

        $statement = $this->charactersPdo->prepare(
            'SELECT ca.guid AS guid, ca.achievement AS achievement,'
            . ' MIN(ca.date) AS first_date, c.account AS account_id,'
            . ' c.name AS name, gm.guildid AS guild_id'
            . ' FROM character_achievement ca'
            . ' JOIN characters c ON c.guid = ca.guid'
            . ' LEFT JOIN guild_member gm ON gm.guid = ca.guid'
            . ' WHERE ca.achievement IN (' . $placeholders . ')'
            . ' GROUP BY ca.guid, ca.achievement, c.account, c.name, gm.guildid',
        );
        foreach ($achievementIds as $index => $achievementId) {
            $statement->bindValue($index + 1, $achievementId, PDO::PARAM_INT);
        }
        $statement->execute();

        $progressByGuid = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $guid = CharacterRow::intValue($row, 'guid');
            $achievementId = CharacterRow::intValue($row, 'achievement');
            $tier = $tierByAchievement[$achievementId] ?? null;
            if ($tier === null) {
                continue;
            }

            $firstDate = CharacterRow::intValue($row, 'first_date');
            $existing = $progressByGuid[$guid] ?? null;
            $progressByGuid[$guid] = $existing === null
                ? self::newRecord($row, $guid, $tier, $firstDate)
                : self::merged($existing, $tier, $firstDate);
        }

        return $progressByGuid;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function newRecord(array $row, int $guid, int $tier, int $firstDate): RaidProgressRecord
    {
        return new RaidProgressRecord(
            guid: $guid,
            accountId: CharacterRow::intValue($row, 'account_id'),
            name: CharacterRow::stringValue($row, 'name'),
            guildId: CharacterRow::nullableIntValue($row, 'guild_id'),
            tier: $tier,
            earliest: $firstDate,
        );
    }

    private static function merged(RaidProgressRecord $existing, int $tier, int $firstDate): RaidProgressRecord
    {
        if ($tier > $existing->tier) {
            return $existing->withDeepest($tier, $firstDate);
        }

        if ($tier === $existing->tier && $firstDate < $existing->earliest) {
            return $existing->withEarliest($firstDate);
        }

        return $existing;
    }
}
