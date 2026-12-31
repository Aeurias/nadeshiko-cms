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
 * Online count = rows with online=1. Worldserver maintains the
 * flag; we just count it. Table name is interpolated SQL (it
 * cannot be bound), so it is identifier-validated first. Tests
 * pass a test-schema table; production uses the default.
 *
 * With BotExclusionService injected this fetches every online
 * row (guid+account) and filters in PHP - realm-scale on purpose,
 * because exclusion lists live in wow_cms and cross-DB joins are
 * banned here. No service injected = legacy COUNT(*) path.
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
