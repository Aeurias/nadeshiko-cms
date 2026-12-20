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
use InvalidArgumentException;
use PDO;

/**
 * PDO persistence for website_bans in wow_cms.
 *
 * Prepared statements only, one query per method, with fixed
 * table and column identifiers: nothing about the SQL shape
 * comes from the caller. The injected connection must default
 * to wow_cms. There are no cross-database joins: account ids
 * are plain copies, and callers resolve usernames elsewhere.
 *
 * banned_at and expires_at are stored as UTC 'Y-m-d H:i:s'
 * strings, matching the DATETIME columns in
 * database/016_website_bans.sql. Re-banning an account replaces
 * the stored row in place through the upsert.
 */
final class PdoWebsiteBanRepository implements WebsiteBanRepositoryInterface, WebsiteBanPurgerInterface
{
    use PdoValueMapping;

    public function __construct(
        private readonly PDO $pdo,
    ) {
    }

    public function ban(
        int $accountId,
        ?string $reason,
        int $bannedBy,
        DateTimeImmutable $now,
        ?DateTimeImmutable $expiresAt,
    ): void {
        $statement = $this->pdo->prepare(
            'INSERT INTO website_bans (account_id, reason, banned_by, banned_at, expires_at)'
            . ' VALUES (?, ?, ?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE'
            . ' reason = VALUES(reason),'
            . ' banned_by = VALUES(banned_by),'
            . ' banned_at = VALUES(banned_at),'
            . ' expires_at = VALUES(expires_at)',
        );
        $statement->bindValue(1, $accountId, PDO::PARAM_INT);
        self::bindNullableString($statement, 2, $reason);
        $statement->bindValue(3, $bannedBy, PDO::PARAM_INT);
        $statement->bindValue(4, self::formatUtc($now), PDO::PARAM_STR);
        self::bindNullableDateTime($statement, 5, $expiresAt);
        $statement->execute();
    }

    public function unban(int $accountId): void
    {
        $statement = $this->pdo->prepare('DELETE FROM website_bans WHERE account_id = ?');
        $statement->bindValue(1, $accountId, PDO::PARAM_INT);
        $statement->execute();
    }

    public function find(int $accountId): ?WebsiteBanRecord
    {
        $statement = $this->pdo->prepare(
            'SELECT account_id, reason, banned_by, banned_at, expires_at'
            . ' FROM website_bans WHERE account_id = ? LIMIT 1',
        );
        $statement->bindValue(1, $accountId, PDO::PARAM_INT);
        $statement->execute();

        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return WebsiteBanRecord::fromRow($row);
    }

    public function isBanned(int $accountId, DateTimeImmutable $now): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT account_id FROM website_bans'
            . ' WHERE account_id = ? AND (expires_at IS NULL OR expires_at > ?) LIMIT 1',
        );
        $statement->bindValue(1, $accountId, PDO::PARAM_INT);
        $statement->bindValue(2, self::formatUtc($now), PDO::PARAM_STR);
        $statement->execute();

        return $statement->fetchColumn() !== false;
    }

    public function listActive(DateTimeImmutable $now, int $limit = 50): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Website ban listing limit must be positive.');
        }

        $statement = $this->pdo->prepare(
            'SELECT account_id, reason, banned_by, banned_at, expires_at'
            . ' FROM website_bans'
            . ' WHERE expires_at IS NULL OR expires_at > ?'
            . ' ORDER BY banned_at DESC, account_id ASC LIMIT ?',
        );
        $statement->bindValue(1, self::formatUtc($now), PDO::PARAM_STR);
        $statement->bindValue(2, $limit, PDO::PARAM_INT);
        $statement->execute();

        $records = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $records[] = WebsiteBanRecord::fromRow($row);
        }

        return $records;
    }

    public function purgeExpiredBefore(DateTimeImmutable $cutoff): int
    {
        $statement = $this->pdo->prepare(
            'DELETE FROM website_bans WHERE expires_at IS NOT NULL AND expires_at < ?',
        );
        $statement->bindValue(1, self::formatUtc($cutoff), PDO::PARAM_STR);
        $statement->execute();

        return $statement->rowCount();
    }

    protected static function rowContext(): string
    {
        return 'website ban column';
    }
}
