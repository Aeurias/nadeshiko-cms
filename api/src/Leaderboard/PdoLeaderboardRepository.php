<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Leaderboard;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use PDOStatement;
use Throwable;

/**
 * PDO access to leaderboard_snapshots. Prepared statements only.
 * Connection must default to wow_cms. replaceBoard swaps one
 * board in a single transaction, so a failed insert keeps the
 * previous snapshot readable.
 */
final class PdoLeaderboardRepository implements LeaderboardRepositoryInterface
{
    public const int MAX_LIST_LIMIT = 100;

    public function __construct(
        private readonly PDO $pdo,
    ) {
    }

    public function replaceBoard(string $boardKey, array $entries, DateTimeImmutable $builtAt): void
    {
        self::assertEntriesBelongToBoard($boardKey, $entries);
        $builtAtString = self::formatUtc($builtAt);

        // One transaction per board, not per rebuild. Kill the process
        // between boards and readers get proper frankenstein bollocks:
        // new levels beside stale raids. Acceptable for a cron snapshot;
        // atomic publication is a bigger job. Not arsed yet.
        $this->pdo->beginTransaction();

        try {
            $deleteStatement = $this->pdo->prepare(
                'DELETE FROM leaderboard_snapshots WHERE board_key = ?',
            );
            $deleteStatement->bindValue(1, $boardKey, PDO::PARAM_STR);
            $deleteStatement->execute();

            $insertStatement = $this->pdo->prepare(
                'INSERT INTO leaderboard_snapshots'
                . ' (board_key, character_guid, account_id, guild_id, character_name, score, achieved_at, built_at)'
                . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            );
            foreach ($entries as $entry) {
                self::bindEntry($insertStatement, $entry, $builtAtString);
                $insertStatement->execute();
            }

            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $exception;
        }
    }

    public function listBoard(string $boardKey, int $limit = 100): array
    {
        if ($limit < 1 || $limit > self::MAX_LIST_LIMIT) {
            throw new InvalidArgumentException(
                'Leaderboard listing limit must be between 1 and ' . self::MAX_LIST_LIMIT . '.',
            );
        }

        $statement = $this->pdo->prepare(
            'SELECT board_key AS board_key, character_guid AS character_guid,'
            . ' account_id AS account_id, guild_id AS guild_id,'
            . ' character_name AS character_name, score AS score,'
            . ' achieved_at AS achieved_at, built_at AS built_at'
            . ' FROM leaderboard_snapshots'
            . ' WHERE board_key = ?'
            . ' ORDER BY score DESC, achieved_at ASC, character_guid ASC LIMIT ?',
        );
        $statement->bindValue(1, $boardKey, PDO::PARAM_STR);
        $statement->bindValue(2, $limit, PDO::PARAM_INT);
        $statement->execute();

        $records = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $records[] = LeaderboardEntryRecord::fromRow($row);
        }

        return $records;
    }

    /**
     * @param list<LeaderboardEntryRecord> $entries
     */
    private static function assertEntriesBelongToBoard(string $boardKey, array $entries): void
    {
        $seenGuids = [];
        foreach ($entries as $entry) {
            if ($entry->boardKey !== $boardKey) {
                throw new InvalidArgumentException(
                    'Leaderboard entries must carry the board key being replaced.',
                );
            }

            if (isset($seenGuids[$entry->characterGuid])) {
                throw new InvalidArgumentException(
                    'Leaderboard entries must not repeat a character guid on one board.',
                );
            }

            $seenGuids[$entry->characterGuid] = true;
        }
    }

    private static function bindEntry(PDOStatement $statement, LeaderboardEntryRecord $entry, string $builtAt): void
    {
        $statement->bindValue(1, $entry->boardKey, PDO::PARAM_STR);
        $statement->bindValue(2, $entry->characterGuid, PDO::PARAM_INT);
        $statement->bindValue(3, $entry->accountId, PDO::PARAM_INT);
        self::bindNullableInt($statement, 4, $entry->guildId);
        $statement->bindValue(5, $entry->characterName, PDO::PARAM_STR);
        $statement->bindValue(6, $entry->score, PDO::PARAM_INT);
        self::bindNullableString($statement, 7, $entry->achievedAt);
        $statement->bindValue(8, $builtAt, PDO::PARAM_STR);
    }

    private static function bindNullableInt(PDOStatement $statement, int $position, ?int $value): void
    {
        if ($value === null) {
            $statement->bindValue($position, null, PDO::PARAM_NULL);

            return;
        }

        $statement->bindValue($position, $value, PDO::PARAM_INT);
    }

    private static function bindNullableString(PDOStatement $statement, int $position, ?string $value): void
    {
        if ($value === null) {
            $statement->bindValue($position, null, PDO::PARAM_NULL);

            return;
        }

        $statement->bindValue($position, $value, PDO::PARAM_STR);
    }

    private static function formatUtc(DateTimeImmutable $value): string
    {
        return $value->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
