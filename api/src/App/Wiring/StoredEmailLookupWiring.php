<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use Closure;
use PDO;

final class StoredEmailLookupWiring
{
    /**
     * Stored-email seam for account mail: reads only the stored
     * acore_auth.account address columns, never request data.
     * GameAccountRecord carries no email yet, so the composition
     * root resolves it here until the Auth layer exposes it.
     *
     * @return Closure(string): ?string
     */
    public static function create(PDO $acorePdo): Closure
    {
        return static function (string $canonicalUsername) use ($acorePdo): ?string {
            $statement = $acorePdo->prepare('SELECT email, reg_mail FROM account WHERE username = ?');
            $statement->bindValue(1, $canonicalUsername, PDO::PARAM_STR);
            $statement->execute();
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                return null;
            }

            foreach (['email', 'reg_mail'] as $column) {
                $value = $row[$column] ?? null;
                if (is_string($value) && trim($value) !== '') {
                    return trim($value);
                }
            }

            return null;
        };
    }
}
