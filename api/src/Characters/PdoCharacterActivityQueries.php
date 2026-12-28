<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Characters;

use InvalidArgumentException;
use PDO;
use PDOStatement;
use UnexpectedValueException;

/**
 * Online-presence and achievement reads behind PdoCharacterRepository.
 *
 * Prepared statements only, with fixed table and column identifiers:
 * nothing about the SQL shape comes from the caller. Rows are
 * hydrated into CharacterRecord, and the achievement columns keep
 * the unsigned-int epoch date as a string for the caller to format.
 */
final class PdoCharacterActivityQueries
{
    public const int ONLINE_LIMIT_MIN = 1;

    public const int ONLINE_LIMIT_MAX = 200;

    public const int ACHIEVEMENTS_LIMIT_MIN = 1;

    public const int ACHIEVEMENTS_LIMIT_MAX = 500;

    private const string ONLINE_SELECT = 'SELECT c.guid AS guid, c.account AS account_id, c.name AS name,'
        . ' c.level AS level, c.class AS class_id, c.race AS race_id,'
        . ' c.gender AS gender, c.online AS online,'
        . ' c.totaltime AS total_time_seconds, c.zone AS zone_id,'
        . ' c.map AS map_id, c.position_x AS position_x, c.position_y AS position_y'
        . ' FROM characters c'
        . ' WHERE c.online = 1'
        . ' ORDER BY c.level DESC, c.name ASC, c.guid ASC';

    public function __construct(
        private readonly PDO $pdo,
    ) {
    }

    /**
     * @return list<CharacterRecord>
     */
    public function listOnline(int $limit, int $offset = 0): array
    {
        if ($limit < self::ONLINE_LIMIT_MIN || $limit > self::ONLINE_LIMIT_MAX) {
            throw new InvalidArgumentException('Online list limit must be between 1 and 200.');
        }

        if ($offset < 0) {
            throw new InvalidArgumentException('Online list offset must not be negative.');
        }

        $statement = $this->pdo->prepare(
            self::ONLINE_SELECT . ' LIMIT ? OFFSET ?',
        );
        $statement->bindValue(1, $limit, PDO::PARAM_INT);
        $statement->bindValue(2, $offset, PDO::PARAM_INT);
        $statement->execute();

        return $this->onlineRecords($statement);
    }

    /**
     * @return list<CharacterRecord>
     */
    public function listOnlineAll(): array
    {
        $statement = $this->pdo->prepare(self::ONLINE_SELECT);
        $statement->execute();

        return $this->onlineRecords($statement);
    }

    /**
     * @return list<CharacterRecord>
     */
    private function onlineRecords(PDOStatement $statement): array
    {
        $records = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $records[] = CharacterRecord::fromRow($row);
        }

        return $records;
    }

    /**
     * @return list<array{achievement: int, created_at: string}>
     */
    public function listAchievementsByGuid(int $guid, int $limit = 100): array
    {
        if ($limit < self::ACHIEVEMENTS_LIMIT_MIN || $limit > self::ACHIEVEMENTS_LIMIT_MAX) {
            throw new InvalidArgumentException('Achievement limit must be between 1 and 500.');
        }

        $statement = $this->pdo->prepare(
            'SELECT achievement, date FROM character_achievement'
            . ' WHERE guid = ? ORDER BY date DESC LIMIT ?',
        );
        $statement->bindValue(1, $guid, PDO::PARAM_INT);
        $statement->bindValue(2, $limit, PDO::PARAM_INT);
        $statement->execute();

        $achievements = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $achievements[] = [
                'achievement' => self::achievementIdFromRow($row),
                'created_at' => self::achievementDateFromRow($row),
            ];
        }

        return $achievements;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function achievementIdFromRow(array $row): int
    {
        $value = $row['achievement'] ?? null;
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }

        throw new UnexpectedValueException('Expected an integer value for achievement column achievement.');
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function achievementDateFromRow(array $row): string
    {
        $value = $row['date'] ?? null;
        if (is_int($value)) {
            return (string) $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return $value;
        }

        if (is_string($value) && $value !== '') {
            return $value;
        }

        throw new UnexpectedValueException('Expected a value for achievement column date.');
    }
}
