<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth\OAuth;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use PDOStatement;
use RuntimeException;
use UnexpectedValueException;

/**
 * PDO persistence for oauth_identities in wow_cms.
 *
 * Prepared statements only, one query per method. Datetimes
 * are stored as UTC 'Y-m-d H:i:s' strings, matching the
 * DATETIME columns in database/009_oauth_identities.sql.
 * There is no foreign key to acore_auth: that lives in a
 * separate database, so account_id is a plain copied value
 * learned while the account owner was signed in.
 */
final class PdoOAuthIdentityRepository implements OAuthIdentityRepositoryInterface
{
    public function __construct(
        private readonly PDO $pdo,
    ) {
    }

    public function findByProvider(string $provider, string $providerUserId): ?OAuthIdentityRecord
    {
        self::requireProvider($provider);
        self::requireProviderUserId($providerUserId);

        $statement = $this->pdo->prepare(
            'SELECT id, provider, provider_user_id, account_id, email, created_at, last_login_at'
            . ' FROM oauth_identities WHERE provider = ? AND provider_user_id = ?',
        );
        $statement->bindValue(1, $provider, PDO::PARAM_STR);
        $statement->bindValue(2, $providerUserId, PDO::PARAM_STR);
        $statement->execute();

        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return self::recordFromRow($row);
    }

    public function findForAccount(string $provider, int $accountId): ?OAuthIdentityRecord
    {
        self::requireProvider($provider);
        if ($accountId < 1) {
            throw new InvalidArgumentException('OAuth identity account id must be positive.');
        }

        $statement = $this->pdo->prepare(
            'SELECT id, provider, provider_user_id, account_id, email, created_at, last_login_at'
            . ' FROM oauth_identities WHERE provider = ? AND account_id = ? LIMIT 1',
        );
        $statement->bindValue(1, $provider, PDO::PARAM_STR);
        $statement->bindValue(2, $accountId, PDO::PARAM_INT);
        $statement->execute();

        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return self::recordFromRow($row);
    }

    /**
     * @return list<OAuthIdentityRecord>
     */
    public function listForAccount(int $accountId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, provider, provider_user_id, account_id, email, created_at, last_login_at'
            . ' FROM oauth_identities WHERE account_id = ? ORDER BY provider ASC',
        );
        $statement->bindValue(1, $accountId, PDO::PARAM_INT);
        $statement->execute();

        $records = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $records[] = self::recordFromRow($row);
        }

        return $records;
    }

    public function linkAccount(
        string $provider,
        string $providerUserId,
        int $accountId,
        ?string $email,
    ): OAuthIdentityRecord {
        self::requireProvider($provider);
        self::requireProviderUserId($providerUserId);
        if ($accountId < 1) {
            throw new InvalidArgumentException('OAuth identity account id must be positive.');
        }

        $statement = $this->pdo->prepare(
            'INSERT INTO oauth_identities (provider, provider_user_id, account_id, email, created_at, last_login_at)'
            . ' VALUES (?, ?, ?, ?, ?, NULL)'
            . ' ON DUPLICATE KEY UPDATE'
            . ' email = IF(account_id = VALUES(account_id), COALESCE(VALUES(email), email), email)',
        );
        $statement->bindValue(1, $provider, PDO::PARAM_STR);
        $statement->bindValue(2, $providerUserId, PDO::PARAM_STR);
        $statement->bindValue(3, $accountId, PDO::PARAM_INT);
        self::bindNullableString($statement, 4, $email);
        $statement->bindValue(5, self::formatUtc(self::nowUtc()), PDO::PARAM_STR);
        $statement->execute();

        $record = $this->findByProvider($provider, $providerUserId);
        if ($record === null) {
            throw new RuntimeException('Linked OAuth identity could not be read back.');
        }

        return $record;
    }

    public function touchLogin(string $provider, string $providerUserId, DateTimeImmutable $at): void
    {
        self::requireProvider($provider);
        self::requireProviderUserId($providerUserId);

        $statement = $this->pdo->prepare(
            'UPDATE oauth_identities SET last_login_at = ? WHERE provider = ? AND provider_user_id = ?',
        );
        $statement->bindValue(1, self::formatUtc($at), PDO::PARAM_STR);
        $statement->bindValue(2, $provider, PDO::PARAM_STR);
        $statement->bindValue(3, $providerUserId, PDO::PARAM_STR);
        $statement->execute();
    }

    public function deleteForAccount(string $provider, int $accountId): void
    {
        self::requireProvider($provider);
        if ($accountId < 1) {
            throw new InvalidArgumentException('OAuth identity account id must be positive.');
        }

        $statement = $this->pdo->prepare(
            'DELETE FROM oauth_identities WHERE provider = ? AND account_id = ?',
        );
        $statement->bindValue(1, $provider, PDO::PARAM_STR);
        $statement->bindValue(2, $accountId, PDO::PARAM_INT);
        $statement->execute();
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function recordFromRow(array $row): OAuthIdentityRecord
    {
        $lastLoginAt = self::rowNullableString($row, 'last_login_at');

        return new OAuthIdentityRecord(
            id: self::rowInt($row, 'id'),
            provider: self::rowString($row, 'provider'),
            providerUserId: self::rowString($row, 'provider_user_id'),
            accountId: self::rowInt($row, 'account_id'),
            email: self::rowNullableString($row, 'email'),
            createdAt: self::parseUtc(self::rowString($row, 'created_at')),
            lastLoginAt: $lastLoginAt === null ? null : self::parseUtc($lastLoginAt),
        );
    }

    private static function requireProvider(string $provider): void
    {
        if (trim($provider) === '') {
            throw new InvalidArgumentException('OAuth identity provider must not be empty.');
        }
    }

    private static function requireProviderUserId(string $providerUserId): void
    {
        if (trim($providerUserId) === '') {
            throw new InvalidArgumentException('OAuth identity provider user id must not be empty.');
        }
    }

    private static function bindNullableString(PDOStatement $statement, int $position, ?string $value): void
    {
        if ($value === null) {
            $statement->bindValue($position, null, PDO::PARAM_NULL);

            return;
        }

        $statement->bindValue($position, $value, PDO::PARAM_STR);
    }

    private static function nowUtc(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    private static function formatUtc(DateTimeImmutable $value): string
    {
        return $value->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private static function parseUtc(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function rowString(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (is_string($value)) {
            return $value;
        }

        if (is_int($value)) {
            return (string) $value;
        }

        throw new UnexpectedValueException('Expected a string value for OAuth identity column ' . $key . '.');
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function rowNullableString(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;
        if ($value === null) {
            return null;
        }

        return self::rowString($row, $key);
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

        throw new UnexpectedValueException('Expected an integer value for OAuth identity column ' . $key . '.');
    }
}
