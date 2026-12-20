<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth\Passkey;

use App\Database\PdoValueMapping;
use DateTimeImmutable;
use PDO;
use RuntimeException;

/**
 * PDO persistence for passkey_credentials in wow_cms.
 *
 * Prepared statements only, one query per method, standard
 * SQL that also runs on SQLite for the unit tests (binary
 * columns bind as PARAM_LOB, which is a blob there and
 * VARBINARY/MEDIUMBLOB here). Datetimes are stored as UTC
 * 'Y-m-d H:i:s' strings, matching database/013.
 */
final class PdoPasskeyCredentialRepository implements PasskeyCredentialRepositoryInterface
{
    use PdoValueMapping;

    public function __construct(
        private readonly PDO $pdo,
    ) {
    }

    public function create(
        int $accountId,
        string $credentialId,
        string $publicKeyCose,
        int $signCount,
        array $transports,
        ?string $name,
        DateTimeImmutable $createdAt,
    ): int {
        $statement = $this->pdo->prepare(
            'INSERT INTO passkey_credentials'
            . ' (account_id, credential_id, public_key_cose, sign_count, transports, name, created_at, last_used_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, NULL)',
        );
        $statement->bindValue(1, $accountId, PDO::PARAM_INT);
        $statement->bindValue(2, $credentialId, PDO::PARAM_LOB);
        $statement->bindValue(3, $publicKeyCose, PDO::PARAM_LOB);
        $statement->bindValue(4, $signCount, PDO::PARAM_INT);
        $statement->bindValue(5, $transports === [] ? null : implode(',', $transports), PDO::PARAM_STR);
        $statement->bindValue(6, $name, PDO::PARAM_STR);
        $statement->bindValue(7, self::formatUtc($createdAt), PDO::PARAM_STR);
        $statement->execute();

        $id = $this->pdo->lastInsertId();
        if ($id === false) {
            throw new RuntimeException('Passkey credential save did not return an id.');
        }

        return (int) $id;
    }

    public function findByCredentialId(string $credentialId): ?PasskeyCredentialRecord
    {
        $statement = $this->pdo->prepare(
            'SELECT id, account_id, credential_id, public_key_cose, sign_count, transports, name, created_at, last_used_at'
            . ' FROM passkey_credentials WHERE credential_id = ?',
        );
        $statement->bindValue(1, $credentialId, PDO::PARAM_LOB);
        $statement->execute();

        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return self::recordFromRow($row);
    }

    public function listForAccount(int $accountId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, account_id, credential_id, public_key_cose, sign_count, transports, name, created_at, last_used_at'
            . ' FROM passkey_credentials WHERE account_id = ?'
            . ' ORDER BY created_at DESC, id DESC LIMIT 50',
        );
        $statement->bindValue(1, $accountId, PDO::PARAM_INT);
        $statement->execute();

        $records = [];
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            $records[] = self::recordFromRow($row);
        }

        return $records;
    }

    public function rename(int $id, int $accountId, string $name): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE passkey_credentials SET name = ? WHERE id = ? AND account_id = ?',
        );
        $statement->bindValue(1, $name, PDO::PARAM_STR);
        $statement->bindValue(2, $id, PDO::PARAM_INT);
        $statement->bindValue(3, $accountId, PDO::PARAM_INT);
        $statement->execute();

        return $statement->rowCount() === 1;
    }

    public function delete(int $id, int $accountId): bool
    {
        $statement = $this->pdo->prepare(
            'DELETE FROM passkey_credentials WHERE id = ? AND account_id = ?',
        );
        $statement->bindValue(1, $id, PDO::PARAM_INT);
        $statement->bindValue(2, $accountId, PDO::PARAM_INT);
        $statement->execute();

        return $statement->rowCount() === 1;
    }

    public function touchSignCount(string $credentialId, int $signCount, DateTimeImmutable $now): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE passkey_credentials SET sign_count = ?, last_used_at = ?'
            . ' WHERE credential_id = ? AND sign_count <= ?',
        );
        $statement->bindValue(1, $signCount, PDO::PARAM_INT);
        $statement->bindValue(2, self::formatUtc($now), PDO::PARAM_STR);
        $statement->bindValue(3, $credentialId, PDO::PARAM_LOB);
        $statement->bindValue(4, $signCount, PDO::PARAM_INT);
        $statement->execute();
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function recordFromRow(array $row): PasskeyCredentialRecord
    {
        $transportsValue = self::rowNullableString($row, 'transports');

        return new PasskeyCredentialRecord(
            id: self::rowInt($row, 'id'),
            accountId: self::rowInt($row, 'account_id'),
            credentialId: self::rowString($row, 'credential_id'),
            publicKeyCose: self::rowString($row, 'public_key_cose'),
            signCount: self::rowInt($row, 'sign_count'),
            transports: $transportsValue === null || $transportsValue === ''
                ? []
                : explode(',', $transportsValue),
            name: self::rowNullableString($row, 'name'),
            createdAt: self::parseUtc(self::rowString($row, 'created_at')),
            lastUsedAt: self::rowNullableString($row, 'last_used_at') === null
                ? null
                : self::parseUtc(self::rowString($row, 'last_used_at')),
        );
    }

    protected static function rowContext(): string
    {
        return 'passkey credential column';
    }
}
