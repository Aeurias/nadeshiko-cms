<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth;

use App\Database\PdoValueMapping;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * PDO access to acore_auth.account.
 *
 * Prepared statements only, one query per method. Salt and verifier
 * are raw 32-byte binary strings and are bound with PDO::PARAM_STR,
 * never as hex or base64 text; the integration test proves the
 * round-trip is byte-exact, including NUL and 0xff bytes.
 */
final class PdoAccountRepository implements AccountRepositoryInterface
{
    use PdoValueMapping;

    public function __construct(
        private readonly PDO $pdo,
    ) {
    }

    public function findByUsername(string $canonicalUsername): ?GameAccountRecord
    {
        $statement = $this->pdo->prepare(
            'SELECT id, username, salt, verifier FROM account WHERE username = ?',
        );
        $statement->bindValue(1, $canonicalUsername, PDO::PARAM_STR);
        $statement->execute();

        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return new GameAccountRecord(
            id: self::rowInt($row, 'id'),
            username: self::rowString($row, 'username'),
            salt: self::rowString($row, 'salt'),
            verifier: self::rowString($row, 'verifier'),
        );
    }

    /**
     * @return list<GameAccountRecord>
     */
    public function searchByUsername(string $partial, int $limit = 20): array
    {
        if ($limit < 1 || $limit > 50) {
            throw new InvalidArgumentException('Account search limit must be between 1 and 50.');
        }

        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($partial));
        $statement = $this->pdo->prepare(
            'SELECT id, username, salt, verifier FROM account'
            . " WHERE username LIKE ? ESCAPE '!'"
            . ' ORDER BY username ASC LIMIT ?',
        );
        $statement->bindValue(1, '%' . $escaped . '%', PDO::PARAM_STR);
        $statement->bindValue(2, $limit, PDO::PARAM_INT);
        $statement->execute();

        $results = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $results[] = new GameAccountRecord(
                id: self::rowInt($row, 'id'),
                username: self::rowString($row, 'username'),
                salt: self::rowString($row, 'salt'),
                verifier: self::rowString($row, 'verifier'),
            );
        }

        return $results;
    }

    public function findById(int $accountId): ?GameAccountRecord
    {
        $statement = $this->pdo->prepare(
            'SELECT id, username, salt, verifier FROM account WHERE id = ?',
        );
        $statement->bindValue(1, $accountId, PDO::PARAM_INT);
        $statement->execute();

        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return new GameAccountRecord(
            id: self::rowInt($row, 'id'),
            username: self::rowString($row, 'username'),
            salt: self::rowString($row, 'salt'),
            verifier: self::rowString($row, 'verifier'),
        );
    }

    public function saveVerifierIfUnchanged(
        int $accountId,
        string $expectedSalt,
        string $expectedVerifier,
        string $salt,
        string $verifier,
    ): bool {
        $statement = $this->pdo->prepare(
            'UPDATE account SET salt = ?, verifier = ? WHERE id = ? AND salt = ? AND verifier = ?',
        );
        $statement->bindValue(1, $salt, PDO::PARAM_STR);
        $statement->bindValue(2, $verifier, PDO::PARAM_STR);
        $statement->bindValue(3, $accountId, PDO::PARAM_INT);
        $statement->bindValue(4, $expectedSalt, PDO::PARAM_STR);
        $statement->bindValue(5, $expectedVerifier, PDO::PARAM_STR);
        $statement->execute();

        return $statement->rowCount() === 1;
    }

    public function saveVerifier(int $accountId, string $salt, string $verifier): void
    {
        self::require32Bytes($salt, 'Salt');
        self::require32Bytes($verifier, 'Verifier');

        $statement = $this->pdo->prepare(
            'UPDATE account SET salt = ?, verifier = ? WHERE id = ?',
        );
        $statement->bindValue(1, $salt, PDO::PARAM_STR);
        $statement->bindValue(2, $verifier, PDO::PARAM_STR);
        $statement->bindValue(3, $accountId, PDO::PARAM_INT);
        $statement->execute();
    }

    public function saveEmail(int $accountId, string $email): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE account SET email = ? WHERE id = ?',
        );
        $statement->bindValue(1, $email, PDO::PARAM_STR);
        $statement->bindValue(2, $accountId, PDO::PARAM_INT);
        $statement->execute();
    }

    /**
     * Create one game account and return its new id.
     *
     * DESCRIBE of the local acore_auth_test.account table (1698 rows,
     * MariaDB 11.4) showed only id (auto-increment), salt and verifier
     * as NOT NULL without a default. Every other NOT NULL column has
     * a safe default: email, reg_mail, mutereason, muteby and os
     * default to '', last_ip and last_attempt_ip default to
     * '127.0.0.1', lock_country to '00', expansion to 2, and the
     * counters (failed_logins, locked, online, Flags, mutetime,
     * locale, recruiter, totaltime) to 0, with joindate handled by
     * current_timestamp(). This schema has no rc or ts column, so
     * nothing needs supplying for them. Only username, salt and
     * verifier are therefore inserted; the defaults shape the rest.
     */
    public function createAccount(string $username, string $salt, string $verifier): int
    {
        self::require32Bytes($salt, 'Salt');
        self::require32Bytes($verifier, 'Verifier');

        $statement = $this->pdo->prepare(
            'INSERT INTO account (username, salt, verifier) VALUES (?, ?, ?)',
        );
        $statement->bindValue(1, $username, PDO::PARAM_STR);
        $statement->bindValue(2, $salt, PDO::PARAM_STR);
        $statement->bindValue(3, $verifier, PDO::PARAM_STR);
        $statement->execute();

        $id = $this->pdo->lastInsertId();
        if ($id === false) {
            throw new RuntimeException('Account creation did not return an id.');
        }

        return (int) $id;
    }

    private static function require32Bytes(string $value, string $label): void
    {
        if (strlen($value) !== Srp6Verifier::SALT_LENGTH) {
            throw new InvalidArgumentException($label . ' must be 32 raw bytes.');
        }
    }

    protected static function rowContext(): string
    {
        return 'account column';
    }
}
