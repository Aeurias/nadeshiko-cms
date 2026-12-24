<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Characters;

use App\Database\PdoValueMapping;
use PDO;

/**
 * PDO access to the operator bot exclusion lists in wow_cms.
 *
 * Prepared statements only, one query per method, with fixed table
 * and column identifiers: nothing about the SQL shape comes from
 * the caller. The injected connection must default to wow_cms.
 * There are no cross-database joins: account and character ids are
 * plain copies, and callers filter in PHP at build time.
 *
 * added_at is stamped with the internal UTC now, stored as a
 * 'Y-m-d H:i:s' string, matching the PdoTokenRepository pattern.
 * Re-adding an existing id updates source and added_by only, so
 * the original added_at is preserved and re-seeding is idempotent.
 */
final class PdoBotExclusionRepository implements BotExclusionRepositoryInterface
{
    use PdoValueMapping;

    public const int MAX_EXCLUDED_ROWS = 1_000_000;

    public function __construct(
        private readonly PDO $pdo,
    ) {
    }

    public function addAccount(int $accountId, string $source, ?string $addedBy = null): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO bot_excluded_accounts (account_id, source, added_by, added_at)'
            . ' VALUES (?, ?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE source = VALUES(source), added_by = COALESCE(VALUES(added_by), added_by)',
        );
        $statement->bindValue(1, $accountId, PDO::PARAM_INT);
        $statement->bindValue(2, $source, PDO::PARAM_STR);
        self::bindNullableString($statement, 3, $addedBy);
        $statement->bindValue(4, self::formatUtc(self::nowUtc()), PDO::PARAM_STR);
        $statement->execute();
    }

    public function removeAccount(int $accountId): void
    {
        $statement = $this->pdo->prepare('DELETE FROM bot_excluded_accounts WHERE account_id = ?');
        $statement->bindValue(1, $accountId, PDO::PARAM_INT);
        $statement->execute();
    }

    public function isAccountExcluded(int $accountId): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT account_id FROM bot_excluded_accounts WHERE account_id = ? LIMIT 1',
        );
        $statement->bindValue(1, $accountId, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchColumn() !== false;
    }

    public function excludedAccountIds(): array
    {
        $statement = $this->pdo->prepare(
            'SELECT account_id FROM bot_excluded_accounts ORDER BY account_id ASC LIMIT ?',
        );
        $statement->bindValue(1, self::MAX_EXCLUDED_ROWS, PDO::PARAM_INT);
        $statement->execute();

        $ids = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $ids[] = self::rowInt($row, 'account_id');
        }

        return $ids;
    }

    public function excludedAccountIdsBySource(string $source): array
    {
        $statement = $this->pdo->prepare(
            'SELECT account_id FROM bot_excluded_accounts WHERE source = ? ORDER BY account_id ASC LIMIT ?',
        );
        $statement->bindValue(1, $source, PDO::PARAM_STR);
        $statement->bindValue(2, self::MAX_EXCLUDED_ROWS, PDO::PARAM_INT);
        $statement->execute();

        $ids = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $ids[] = self::rowInt($row, 'account_id');
        }

        return $ids;
    }

    public function addCharacter(int $guid, string $source, ?string $addedBy = null): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO bot_excluded_characters (guid, source, added_by, added_at)'
            . ' VALUES (?, ?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE source = VALUES(source), added_by = COALESCE(VALUES(added_by), added_by)',
        );
        $statement->bindValue(1, $guid, PDO::PARAM_INT);
        $statement->bindValue(2, $source, PDO::PARAM_STR);
        self::bindNullableString($statement, 3, $addedBy);
        $statement->bindValue(4, self::formatUtc(self::nowUtc()), PDO::PARAM_STR);
        $statement->execute();
    }

    public function removeCharacter(int $guid): void
    {
        $statement = $this->pdo->prepare('DELETE FROM bot_excluded_characters WHERE guid = ?');
        $statement->bindValue(1, $guid, PDO::PARAM_INT);
        $statement->execute();
    }

    public function isCharacterExcluded(int $guid): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT guid FROM bot_excluded_characters WHERE guid = ? LIMIT 1',
        );
        $statement->bindValue(1, $guid, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchColumn() !== false;
    }

    public function excludedCharacterGuids(): array
    {
        $statement = $this->pdo->prepare(
            'SELECT guid FROM bot_excluded_characters ORDER BY guid ASC LIMIT ?',
        );
        $statement->bindValue(1, self::MAX_EXCLUDED_ROWS, PDO::PARAM_INT);
        $statement->execute();

        $guids = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $guids[] = self::rowInt($row, 'guid');
        }

        return $guids;
    }

    public function excludedCharacterGuidsBySource(string $source): array
    {
        $statement = $this->pdo->prepare(
            'SELECT guid FROM bot_excluded_characters WHERE source = ? ORDER BY guid ASC LIMIT ?',
        );
        $statement->bindValue(1, $source, PDO::PARAM_STR);
        $statement->bindValue(2, self::MAX_EXCLUDED_ROWS, PDO::PARAM_INT);
        $statement->execute();

        $guids = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $guids[] = self::rowInt($row, 'guid');
        }

        return $guids;
    }

    protected static function rowContext(): string
    {
        return 'bot exclusion column';
    }
}
