<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Session;

use App\Database\PdoValueMapping;
use DateTimeImmutable;
use PDO;

/**
 * Deletion queries for the sessions table.
 *
 * Prepared statements only, one query per branch. Expiry sweeps by
 * idle and absolute expiry separately and returns the sum of both
 * row counts, so a row expired on both grounds counts once per
 * sweep statement that removed it.
 */
final class PdoSessionDeleter
{
    use PdoValueMapping;

    public function __construct(
        private readonly PDO $pdo,
    ) {
    }

    public function deleteByTokenHash(string $tokenHash): void
    {
        $statement = $this->pdo->prepare(
            'DELETE FROM sessions WHERE token_hash = ?',
        );
        $statement->bindValue(1, $tokenHash, PDO::PARAM_STR);
        $statement->execute();
    }

    public function deleteAllForAccount(int $accountId, ?string $exceptTokenHash): void
    {
        if ($exceptTokenHash === null) {
            $statement = $this->pdo->prepare(
                'DELETE FROM sessions WHERE account_id = ?',
            );
            $statement->bindValue(1, $accountId, PDO::PARAM_INT);
            $statement->execute();

            return;
        }

        $statement = $this->pdo->prepare(
            'DELETE FROM sessions WHERE account_id = ? AND token_hash <> ?',
        );
        $statement->bindValue(1, $accountId, PDO::PARAM_INT);
        $statement->bindValue(2, $exceptTokenHash, PDO::PARAM_STR);
        $statement->execute();
    }

    public function deleteOthersForAccount(int $accountId, string $exceptTokenHash): void
    {
        $this->deleteAllForAccount($accountId, $exceptTokenHash);
    }

    public function deleteExpired(DateTimeImmutable $now): int
    {
        $nowString = self::formatUtc($now);

        $byIdle = $this->pdo->prepare(
            'DELETE FROM sessions WHERE idle_expires_at <= ?',
        );
        $byIdle->bindValue(1, $nowString, PDO::PARAM_STR);
        $byIdle->execute();

        $byAbsolute = $this->pdo->prepare(
            'DELETE FROM sessions WHERE absolute_expires_at <= ?',
        );
        $byAbsolute->bindValue(1, $nowString, PDO::PARAM_STR);
        $byAbsolute->execute();

        return $byIdle->rowCount() + $byAbsolute->rowCount();
    }

    protected static function rowContext(): string
    {
        return 'session column';
    }
}
