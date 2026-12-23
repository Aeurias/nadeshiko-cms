<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Status;

use App\Characters\BotExclusionService;
use InvalidArgumentException;
use PDO;
use UnexpectedValueException;

/**
 * Online player count from the characters table on an
 * acore_characters connection.
 *
 * The AzerothCore world server maintains the online flag on each
 * character row, so a count of rows with online = 1 is the player
 * count. The query has no values to bind, so it is prepared and
 * executed with no parameters. The table name is the only piece
 * interpolated into the SQL, and it is validated as a plain
 * identifier (optionally schema-qualified) before use, because an
 * identifier cannot be bound as a prepared-statement parameter.
 * Tests pass a test-schema table name; production uses the default.
 *
 * When a BotExclusionService is injected, the count is bot-aware:
 * online rows are fetched with their guid and account, both
 * exclusion sets are fetched once for that count as a snapshot,
 * and only rows whose account and guid are both outside the
 * excluded sets are counted. The row fetch is online-set-sized by
 * design (realm-scale), because the wow_cms exclusion lists live
 * on a different connection than acore_characters, so there are
 * no cross-database joins; filtering happens in PHP on the
 * characters connection alone. When no service is injected, the
 * legacy SELECT COUNT(*) path is used unchanged.
 */
final class PdoOnlineCountReader implements OnlineCountReaderInterface
{
    public const string DEFAULT_TABLE_NAME = 'characters';

    private readonly string $tableName;

    public function __construct(
        private readonly PDO $pdo,
        string $tableName = self::DEFAULT_TABLE_NAME,
        private readonly ?BotExclusionService $botExclusions = null,
    ) {
        $this->tableName = self::validatedTableName($tableName);
    }

    public function countOnline(): int
    {
        if ($this->botExclusions !== null) {
            return $this->countOnlineExcludingBots($this->botExclusions);
        }

        return $this->countOnlineLegacy();
    }

    private function countOnlineLegacy(): int
    {

        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM ' . $this->quotedTableName() . ' WHERE online = 1',
        );
        $statement->execute();

        $count = $statement->fetchColumn();
        if (is_int($count)) {
            return $count;
        }

        if (is_string($count) && is_numeric($count)) {
            return (int) $count;
        }

        throw new UnexpectedValueException('Online count query did not return an integer count.');
    }

    private function countOnlineExcludingBots(BotExclusionService $botExclusions): int
    {
        $excludedAccountIds = $botExclusions->excludedAccountIdSetFor('online');
        $excludedCharacterGuids = $botExclusions->excludedCharacterGuidSetFor('online');

        if ($excludedAccountIds === [] && $excludedCharacterGuids === []) {
            return $this->countOnlineLegacy();
        }

        $statement = $this->pdo->prepare(
            'SELECT guid, account FROM ' . $this->quotedTableName() . ' WHERE online = 1',
        );
        $statement->execute();

        $count = 0;
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $guid = (int) ($row['guid'] ?? 0);
            $accountId = (int) ($row['account'] ?? 0);

            if (array_key_exists($accountId, $excludedAccountIds)) {
                continue;
            }

            if (array_key_exists($guid, $excludedCharacterGuids)) {
                continue;
            }

            $count++;
        }

        return $count;
    }

    private static function validatedTableName(string $tableName): string
    {
        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?\z/', $tableName) !== 1) {
            throw new InvalidArgumentException('Online count table name must be a plain SQL identifier.');
        }

        return $tableName;
    }

    private function quotedTableName(): string
    {
        $parts = explode('.', $this->tableName);

        return implode('.', array_map(
            static fn (string $part): string => '`' . $part . '`',
            $parts,
        ));
    }
}
