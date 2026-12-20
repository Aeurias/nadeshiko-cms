<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth;

use App\Database\PdoValueMapping;
use DateTimeImmutable;
use PDO;

/**
 * PDO persistence for admin_accounts in wow_cms.
 *
 * Prepared statements only, one query per method, with fixed
 * table and column identifiers: nothing about the SQL shape
 * comes from the caller. The injected connection must default
 * to wow_cms. There are no cross-database joins: account ids
 * are plain copies, and callers resolve usernames elsewhere.
 *
 * granted_at is stored as a UTC 'Y-m-d H:i:s' string, matching
 * the DATETIME columns in database/012_admin_accounts.sql.
 * Re-granting an existing admin updates nothing that is already
 * recorded: COALESCE keeps the stored granted_by and the stored
 * granted_at, and only fills a granted_by that was null.
 */
final class PdoAdminAccountRepository implements AdminAccountRepositoryInterface
{
    use PdoValueMapping;

    public function __construct(
        private readonly PDO $pdo,
    ) {
    }

    public function isAdmin(int $accountId): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT account_id FROM admin_accounts WHERE account_id = ? LIMIT 1',
        );
        $statement->bindValue(1, $accountId, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchColumn() !== false;
    }

    public function grant(int $accountId, ?string $grantedBy, DateTimeImmutable $now): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO admin_accounts (account_id, granted_by, granted_at)'
            . ' VALUES (?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE'
            . ' granted_by = COALESCE(granted_by, VALUES(granted_by)),'
            . ' granted_at = COALESCE(granted_at, VALUES(granted_at))',
        );
        $statement->bindValue(1, $accountId, PDO::PARAM_INT);
        self::bindNullableString($statement, 2, $grantedBy);
        $statement->bindValue(3, self::formatUtc($now), PDO::PARAM_STR);
        $statement->execute();
    }

    public function revoke(int $accountId): void
    {
        $statement = $this->pdo->prepare('DELETE FROM admin_accounts WHERE account_id = ? AND (SELECT COUNT(*) FROM admin_accounts) > 1');
        $statement->bindValue(1, $accountId, PDO::PARAM_INT);
        $statement->execute();
    }

    public function listAdminIds(): array
    {
        $statement = $this->pdo->prepare(
            'SELECT account_id FROM admin_accounts ORDER BY account_id ASC',
        );
        $statement->execute();

        $ids = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $ids[] = self::rowInt($row, 'account_id');
        }

        return $ids;
    }

    protected static function rowContext(): string
    {
        return 'admin account column';
    }
}
