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
 * PDO acore_auth.account. One query per method. Salt/verifier
 * are raw 32-byte binary bound as PARAM_STR - never hex/base64
 * text. Integration test proves the round-trip byte-exact,
 * NUL bytes and 0xff included. If someone "simplifies" this to
 * text binding, logins break silently. Do not.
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
     * Only username/salt/verifier are inserted because they are
     * the only NOT NULL columns without defaults (verified by
     * DESCRIBE on acore_auth_test, MariaDB 11.4). Everything else
     * defaults: emails '', IPs '127.0.0.1', expansion 2, counters
     * 0, joindate now(). No rc/ts columns exist. If upstream
     * adds a NOT NULL column, this insert breaks loudly - good.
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
