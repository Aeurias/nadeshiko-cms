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
 * Builds the achievement count board from character_achievement rows.
 */
final class AchievementCountBoardBuilder
{
    public function __construct(
        private readonly PDO $charactersPdo,
        private readonly LeaderboardSnapshotWriter $snapshots,
        private readonly LeaderboardExclusions $exclusions,
    ) {
    }

    public function build(): int
    {
        $entries = [];
        $offset = 0;
        do {
            $rows = $this->fetchCandidates($offset);
            foreach ($rows as $row) {
                $entry = $this->entryFromRow($row);
                if ($entry !== null) {
                    $entries[] = $entry;
                }
            }

            $offset += count($rows);
        } while (count($rows) === LeaderboardBuildRules::CANDIDATE_LIMIT
            && count($entries) < LeaderboardBuildRules::BOARD_LIMIT);

        return $this->snapshots->replace(
            LeaderboardEntryRecord::BOARD_ACHIEVEMENT_COUNT,
            array_slice($entries, 0, LeaderboardBuildRules::BOARD_LIMIT),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchCandidates(int $offset): array
    {
        $statement = $this->charactersPdo->prepare(
            'SELECT c.guid AS guid, c.account AS account_id, c.name AS name,'
            . ' COUNT(*) AS achievement_count, gm.guildid AS guild_id'
            . ' FROM character_achievement ca'
            . ' JOIN characters c ON c.guid = ca.guid'
            . ' LEFT JOIN guild_member gm ON gm.guid = c.guid'
            . ' GROUP BY c.guid, c.account, c.name, gm.guildid'
            . ' ORDER BY achievement_count DESC, c.guid ASC LIMIT ? OFFSET ?',
        );
        $statement->bindValue(1, LeaderboardBuildRules::CANDIDATE_LIMIT, PDO::PARAM_INT);
        $statement->bindValue(2, $offset, PDO::PARAM_INT);
        $statement->execute();

        return array_values($statement->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * @param array<string, mixed> $row
     */
    private function entryFromRow(array $row): ?LeaderboardEntryRecord
    {
        $guid = CharacterRow::intValue($row, 'guid');
        $accountId = CharacterRow::intValue($row, 'account_id');
        if ($this->exclusions->excludes($accountId, $guid)) {
            return null;
        }

        return new LeaderboardEntryRecord(
            boardKey: LeaderboardEntryRecord::BOARD_ACHIEVEMENT_COUNT,
            characterGuid: $guid,
            accountId: $accountId,
            guildId: CharacterRow::nullableIntValue($row, 'guild_id'),
            characterName: CharacterRow::stringValue($row, 'name'),
            score: CharacterRow::intValue($row, 'achievement_count'),
            achievedAt: null,
        );
    }
}
