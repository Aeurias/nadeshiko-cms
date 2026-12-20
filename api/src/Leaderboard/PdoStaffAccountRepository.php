<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Leaderboard;

use PDO;
use UnexpectedValueException;

/**
 * PDO access to acore_auth.account_access for staff exclusion.
 *
 * One prepared statement with a fixed SQL shape, no values built
 * from the caller. The injected connection must default to
 * acore_auth. Only account ids are read, never usernames or
 * credentials, so the result carries nothing sensitive.
 *
 * account_access holds one row per account and realm, so an
 * account with any realm grant above zero is staff. This pin of
 * AzerothCore has no gmlevel column on account itself.
 */
final class PdoStaffAccountRepository implements StaffAccountRepositoryInterface
{
    public const int MAX_STAFF_ROWS = 1_000_000;

    public function __construct(
        private readonly PDO $pdo,
    ) {
    }

    public function staffAccountIds(): array
    {
        $statement = $this->pdo->prepare(
            'SELECT DISTINCT id FROM account_access WHERE gmlevel > 0 ORDER BY id ASC LIMIT ?',
        );
        $statement->bindValue(1, self::MAX_STAFF_ROWS, PDO::PARAM_INT);
        $statement->execute();

        $ids = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $ids[] = self::rowInt($row, 'id');
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function rowInt(array $row, string $key): int
    {
        $value = $row[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }

        throw new UnexpectedValueException('Expected an integer value for account access column ' . $key . '.');
    }
}
