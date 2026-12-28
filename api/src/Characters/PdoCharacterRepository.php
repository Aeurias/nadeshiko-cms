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
use PDOException;

/**
 * PDO read access to acore_characters.characters and guild_member.
 *
 * Prepared statements only, with fixed table and column
 * identifiers: nothing about the SQL shape comes from
 * the caller. The injected connection must default to the
 * characters database. Guild membership is read from guild_member
 * with a join, because characters carries no guildid column.
 *
 * findByName() runs in two steps. The fast path uses a plain
 * `name = ?` comparison, so on the utf8mb4_bin schema it can use
 * idx_name for an exact stored-name match. Only on a miss does the
 * fallback pin an explicit utf8mb4_unicode_ci collation to keep the
 * case-insensitive contract. That fallback cannot use idx_name and
 * scans, so it pays the collation cost only when the fast path
 * misses. A functional index on the collated expression would
 * remove the scan, but it would need DDL on acore_characters, a
 * database the CMS does not own.
 */
final class PdoCharacterRepository implements CharacterRepositoryInterface
{
    public const int LIST_BY_ACCOUNT_LIMIT = 50;
    public const int GUILD_ROSTER_LIMIT = 500;
    public const int ACHIEVEMENTS_LIMIT_MIN = PdoCharacterActivityQueries::ACHIEVEMENTS_LIMIT_MIN;
    public const int ACHIEVEMENTS_LIMIT_MAX = PdoCharacterActivityQueries::ACHIEVEMENTS_LIMIT_MAX;
    public const int ONLINE_LIMIT_MIN = PdoCharacterActivityQueries::ONLINE_LIMIT_MIN;
    public const int ONLINE_LIMIT_MAX = PdoCharacterActivityQueries::ONLINE_LIMIT_MAX;

    private readonly PdoCharacterActivityQueries $activityQueries;

    public function __construct(
        private readonly PDO $pdo,
    ) {
        $this->activityQueries = new PdoCharacterActivityQueries($pdo);
    }

    public function listByAccountId(int $accountId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT c.guid AS guid, c.account AS account_id, c.name AS name,'
            . ' c.level AS level, c.class AS class_id, c.race AS race_id,'
            . ' c.gender AS gender, gm.guildid AS guild_id, c.online AS online,'
            . ' c.totaltime AS total_time_seconds, c.at_login AS at_login'
            . ' FROM characters c'
            . ' LEFT JOIN guild_member gm ON gm.guid = c.guid'
            . ' WHERE c.account = ?'
            . ' ORDER BY c.level DESC, c.name ASC LIMIT ?',
        );
        $statement->bindValue(1, $accountId, PDO::PARAM_INT);
        $statement->bindValue(2, self::LIST_BY_ACCOUNT_LIMIT, PDO::PARAM_INT);
        $statement->execute();

        $records = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $records[] = self::recordFromRow($row);
        }

        return $records;
    }

    public function listOnline(int $limit, int $offset = 0): array
    {
        return $this->activityQueries->listOnline($limit, $offset);
    }

    public function listOnlineAll(): array
    {
        return $this->activityQueries->listOnlineAll();
    }

    public function findByGuid(int $guid): ?CharacterRecord
    {
        $statement = $this->pdo->prepare(
            'SELECT c.guid AS guid, c.account AS account_id, c.name AS name,'
            . ' c.level AS level, c.class AS class_id, c.race AS race_id,'
            . ' c.gender AS gender, gm.guildid AS guild_id, c.online AS online,'
            . ' c.totaltime AS total_time_seconds, c.at_login AS at_login'
            . ' FROM characters c'
            . ' LEFT JOIN guild_member gm ON gm.guid = c.guid'
            . ' WHERE c.guid = ? LIMIT 1',
        );
        $statement->bindValue(1, $guid, PDO::PARAM_INT);
        $statement->execute();

        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return self::recordFromRow($row);
    }

    public function guildRoster(int $guildId): array
    {
        try {
            $rows = $this->guildRosterRows($guildId, true);
        } catch (PDOException $error) {
            // Older databases may not carry guild_rank; rank names then
            // fall back to the numeric rank in the handler.
            if ((int) ($error->errorInfo[1] ?? 0) !== 1146) {
                throw $error;
            }
            $rows = $this->guildRosterRows($guildId, false);
        }

        $records = [];
        foreach ($rows as $row) {
            $records[] = self::recordFromRow($row);
        }

        return $records;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function guildRosterRows(int $guildId, bool $withRankNames): array
    {
        $statement = $this->pdo->prepare(
            'SELECT c.guid AS guid, c.account AS account_id, c.name AS name,'
            . ' c.level AS level, c.class AS class_id, c.race AS race_id,'
            . ' c.gender AS gender, gm.guildid AS guild_id, c.online AS online,'
            . ' c.totaltime AS total_time_seconds, c.at_login AS at_login, gm.rank AS guild_rank'
            . ($withRankNames ? ', gr.rname AS guild_rank_name' : '')
            . ' FROM guild_member gm'
            . ' JOIN characters c ON c.guid = gm.guid'
            . ($withRankNames ? ' LEFT JOIN guild_rank gr ON gr.guildid = gm.guildid AND gr.rid = gm.rank' : '')
            . ' WHERE gm.guildid = ?'
            . ' ORDER BY gm.rank ASC, c.level DESC, c.name ASC LIMIT ?',
        );
        $statement->bindValue(1, $guildId, PDO::PARAM_INT);
        $statement->bindValue(2, self::GUILD_ROSTER_LIMIT, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public function searchGuildsByName(string $query, int $limit = 10): array
    {
        if ($limit < 1 || $limit > 50) {
            throw new InvalidArgumentException('Guild search limit must be between 1 and 50.');
        }

        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $query);
        $statement = $this->pdo->prepare(
            'SELECT g.guildid AS guild_id, g.name AS guild_name, COUNT(m.guid) AS member_count,'
            . ' g.leaderguid AS leader_guid, COALESCE(c.account, 0) AS leader_account_id'
            . ' FROM guild g'
            . ' LEFT JOIN guild_member m ON m.guildid = g.guildid'
            . ' LEFT JOIN characters c ON c.guid = g.leaderguid'
            . " WHERE g.name LIKE ? ESCAPE '!'"
            . ' GROUP BY g.guildid, g.name, g.leaderguid, c.account'
            . ' ORDER BY member_count DESC, g.name ASC'
            . ' LIMIT ?',
        );
        $statement->bindValue(1, '%' . $escaped . '%', PDO::PARAM_STR);
        $statement->bindValue(2, $limit, PDO::PARAM_INT);
        $statement->execute();

        $results = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $results[] = [
                'guildId' => (int) $row['guild_id'],
                'name' => (string) $row['guild_name'],
                'memberCount' => (int) $row['member_count'],
                'leaderGuid' => (int) $row['leader_guid'],
                'leaderAccountId' => (int) $row['leader_account_id'],
            ];
        }

        return $results;
    }

    public function guildNamesByIds(array $guildIds): array
    {
        $ids = [];
        foreach ($guildIds as $guildId) {
            if ($guildId > 0) {
                $ids[$guildId] = true;
            }
        }

        if ($ids === []) {
            return [];
        }

        $ids = array_keys($ids);
        $statement = $this->pdo->prepare(
            'SELECT guildid, name FROM guild WHERE guildid IN ('
            . implode(',', array_fill(0, count($ids), '?'))
            . ')',
        );
        foreach ($ids as $position => $guildId) {
            $statement->bindValue($position + 1, $guildId, PDO::PARAM_INT);
        }
        $statement->execute();

        $names = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $names[(int) $row['guildid']] = (string) $row['name'];
        }

        return $names;
    }

    public function findByName(string $name): ?CharacterRecord
    {
        $record = $this->findByIndexedName($name);
        if ($record !== null) {
            return $record;
        }

        // AzerothCore stores names title-cased, so a case-mismatched
        // lookup usually still hits the name index after this step.
        // Exotic names fall through to the collation scan.
        $titleCased = mb_convert_case($name, MB_CASE_TITLE, 'UTF-8');
        if ($titleCased !== $name) {
            $record = $this->findByIndexedName($titleCased);
            if ($record !== null) {
                return $record;
            }
        }

        return $this->findByCollatedName($name);
    }

    private function findByIndexedName(string $name): ?CharacterRecord
    {
        $statement = $this->pdo->prepare(
            'SELECT c.guid AS guid, c.account AS account_id, c.name AS name,'
            . ' c.level AS level, c.class AS class_id, c.race AS race_id,'
            . ' c.gender AS gender, gm.guildid AS guild_id, c.online AS online,'
            . ' c.totaltime AS total_time_seconds, c.at_login AS at_login'
            . ' FROM characters c'
            . ' LEFT JOIN guild_member gm ON gm.guid = c.guid'
            . ' WHERE c.name = ?'
            . ' ORDER BY c.guid ASC LIMIT 1',
        );
        $statement->bindValue(1, $name, PDO::PARAM_STR);
        $statement->execute();

        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : self::recordFromRow($row);
    }

    private function findByCollatedName(string $name): ?CharacterRecord
    {
        $statement = $this->pdo->prepare(
            'SELECT c.guid AS guid, c.account AS account_id, c.name AS name,'
            . ' c.level AS level, c.class AS class_id, c.race AS race_id,'
            . ' c.gender AS gender, gm.guildid AS guild_id, c.online AS online,'
            . ' c.totaltime AS total_time_seconds, c.at_login AS at_login'
            . ' FROM characters c'
            . ' LEFT JOIN guild_member gm ON gm.guid = c.guid'
            . ' WHERE c.name COLLATE utf8mb4_unicode_ci = ?'
            . ' ORDER BY c.guid ASC LIMIT 1',
        );
        $statement->bindValue(1, $name, PDO::PARAM_STR);
        $statement->execute();

        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : self::recordFromRow($row);
    }

    /**
     * @return list<array{achievement: int, created_at: string}>
     */
    public function listAchievementsByGuid(int $guid, int $limit = 100): array
    {
        return $this->activityQueries->listAchievementsByGuid($guid, $limit);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function recordFromRow(array $row): CharacterRecord
    {
        return CharacterRecord::fromRow($row);
    }
}
