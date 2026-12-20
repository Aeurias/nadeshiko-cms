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
use RuntimeException;
use Throwable;

/**
 * PDO persistence for token_records in wow_cms.
 *
 * Prepared statements only, one query per method. Datetimes are
 * stored as UTC 'Y-m-d H:i:s' strings, matching the DATETIME
 * columns in database/001_identities.sql.
 */
final class PdoTokenRepository implements TokenRepositoryInterface
{
    use PdoValueMapping;

    public function __construct(
        private readonly PDO $pdo,
    ) {
    }

    public function save(
        string $username,
        TokenPurpose $purpose,
        string $tokenHash,
        DateTimeImmutable $expiresAt,
        ?string $email = null,
    ): int {
        $statement = $this->pdo->prepare(
            'INSERT INTO token_records (username, purpose, token_hash, email, created_at, expires_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?)',
        );
        $statement->bindValue(1, $username, PDO::PARAM_STR);
        $statement->bindValue(2, $purpose->value, PDO::PARAM_STR);
        $statement->bindValue(3, $tokenHash, PDO::PARAM_STR);
        $statement->bindValue(4, $email, $email === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $statement->bindValue(5, self::formatUtc(self::nowUtc()), PDO::PARAM_STR);
        $statement->bindValue(6, self::formatUtc($expiresAt), PDO::PARAM_STR);
        $statement->execute();

        $id = $this->pdo->lastInsertId();
        if ($id === false) {
            throw new RuntimeException('Token save did not return an id.');
        }

        return (int) $id;
    }

    public function findActive(
        string $username,
        TokenPurpose $purpose,
        string $tokenHash,
    ): ?TokenRecord {
        $statement = $this->pdo->prepare(
            'SELECT id, username, purpose, token_hash, created_at, expires_at, consumed_at, email'
            . ' FROM token_records'
            . ' WHERE username = ? AND purpose = ? AND token_hash = ?'
            . ' AND consumed_at IS NULL AND expires_at > ?',
        );
        $statement->bindValue(1, $username, PDO::PARAM_STR);
        $statement->bindValue(2, $purpose->value, PDO::PARAM_STR);
        $statement->bindValue(3, $tokenHash, PDO::PARAM_STR);
        $statement->bindValue(4, self::formatUtc(self::nowUtc()), PDO::PARAM_STR);
        $statement->execute();

        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return self::recordFromRow($row);
    }

    public function findActiveByHash(TokenPurpose $purpose, string $tokenHash): ?TokenRecord
    {
        $statement = $this->pdo->prepare(
            'SELECT id, username, purpose, token_hash, created_at, expires_at, consumed_at, email'
            . ' FROM token_records'
            . ' WHERE purpose = ? AND token_hash = ?'
            . ' AND consumed_at IS NULL AND expires_at > ?',
        );
        $statement->bindValue(1, $purpose->value, PDO::PARAM_STR);
        $statement->bindValue(2, $tokenHash, PDO::PARAM_STR);
        $statement->bindValue(3, self::formatUtc(self::nowUtc()), PDO::PARAM_STR);
        $statement->execute();

        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return self::recordFromRow($row);
    }

    public function consume(int $id): bool
    {
        $nowString = self::formatUtc(self::nowUtc());
        $statement = $this->pdo->prepare(
            'UPDATE token_records SET consumed_at = ?'
            . ' WHERE id = ? AND consumed_at IS NULL AND expires_at > ?',
        );
        $statement->bindValue(1, $nowString, PDO::PARAM_STR);
        $statement->bindValue(2, $id, PDO::PARAM_INT);
        $statement->bindValue(3, $nowString, PDO::PARAM_STR);
        $statement->execute();

        return $statement->rowCount() === 1;
    }

    public function deleteActiveForUsername(string $username, TokenPurpose $purpose): void
    {
        $statement = $this->pdo->prepare(
            'DELETE FROM token_records WHERE username = ? AND purpose = ? AND consumed_at IS NULL',
        );
        $statement->bindValue(1, $username, PDO::PARAM_STR);
        $statement->bindValue(2, $purpose->value, PDO::PARAM_STR);
        $statement->execute();
    }

    public function replaceActive(
        string $username,
        TokenPurpose $purpose,
        string $tokenHash,
        DateTimeImmutable $expiresAt,
        ?string $email = null,
    ): int {
        $this->pdo->beginTransaction();

        try {
            $this->deleteActiveForUsername($username, $purpose);
            $id = $this->save($username, $purpose, $tokenHash, $expiresAt, $email);
            $this->pdo->commit();

            return $id;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $exception;
        }
    }

    public function deleteAllForUsername(string $canonicalUsername): int
    {
        $statement = $this->pdo->prepare('DELETE FROM token_records WHERE username = ?');
        $statement->bindValue(1, $canonicalUsername, PDO::PARAM_STR);
        $statement->execute();

        return $statement->rowCount();
    }

    public function countForUsername(string $canonicalUsername): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM token_records WHERE username = ?');
        $statement->bindValue(1, $canonicalUsername, PDO::PARAM_STR);
        $statement->execute();

        return (int) $statement->fetchColumn();
    }

    public function deleteExpired(): int
    {
        $statement = $this->pdo->prepare(
            'DELETE FROM token_records WHERE expires_at <= ?',
        );
        $statement->bindValue(1, self::formatUtc(self::nowUtc()), PDO::PARAM_STR);
        $statement->execute();

        return $statement->rowCount();
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function recordFromRow(array $row): TokenRecord
    {
        return new TokenRecord(
            id: self::rowInt($row, 'id'),
            username: self::rowString($row, 'username'),
            purpose: TokenPurpose::from(self::rowString($row, 'purpose')),
            tokenHash: self::rowString($row, 'token_hash'),
            createdAt: self::parseUtc(self::rowString($row, 'created_at')),
            expiresAt: self::parseUtc(self::rowString($row, 'expires_at')),
            consumedAt: self::rowNullableString($row, 'consumed_at') === null
                ? null
                : self::parseUtc(self::rowString($row, 'consumed_at')),
            email: self::rowNullableString($row, 'email'),
        );
    }

    protected static function rowContext(): string
    {
        return 'token column';
    }
}
