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
use RuntimeException;

/**
 * PDO persistence for security_events in wow_cms.
 *
 * Prepared statements only, one query per method. Datetimes are
 * stored as UTC 'Y-m-d H:i:s' strings, matching the DATETIME
 * columns in database/005_security_events.sql. There is no
 * foreign key to acore_auth: that lives in a separate database,
 * so account_id is a plain copied value and is null for
 * failures against an unknown username.
 */
final class PdoSecurityEventRepository implements SecurityEventRepositoryInterface
{
    use PdoValueMapping;

    private const CANONICAL_USERNAME_MAX_CODE_POINTS = 32;
    private const AUTH_METHOD_MAX_CODE_POINTS = 32;
    private const IP_ADDRESS_MAX_CODE_POINTS = 45;
    private const USER_AGENT_MAX_CODE_POINTS = 255;
    private const MAX_LIST_LIMIT = 200;
    private const MAX_LIST_OFFSET = 10000;

    public function __construct(
        private readonly PDO $pdo,
    ) {
    }

    public function record(
        ?int $accountId,
        ?string $canonicalUsername,
        SecurityEventType $type,
        ?string $authMethod,
        ?string $ipAddress,
        ?string $userAgent,
    ): int {
        $statement = $this->pdo->prepare(
            'INSERT INTO security_events'
            . ' (account_id, canonical_username, event_type, auth_method, ip_address, user_agent, created_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?)',
        );
        self::bindNullableInt($statement, 1, $accountId);
        self::bindNullableString(
            $statement,
            2,
            self::normaliseNullable($canonicalUsername, self::CANONICAL_USERNAME_MAX_CODE_POINTS),
        );
        $statement->bindValue(3, $type->value, PDO::PARAM_STR);
        self::bindNullableString(
            $statement,
            4,
            self::normaliseNullable($authMethod, self::AUTH_METHOD_MAX_CODE_POINTS),
        );
        self::bindNullableString(
            $statement,
            5,
            self::normaliseNullable($ipAddress, self::IP_ADDRESS_MAX_CODE_POINTS),
        );
        self::bindNullableString(
            $statement,
            6,
            self::normaliseNullable($userAgent, self::USER_AGENT_MAX_CODE_POINTS),
        );
        $statement->bindValue(7, self::formatUtc(self::nowUtc()), PDO::PARAM_STR);
        $statement->execute();

        $id = $this->pdo->lastInsertId();
        if ($id === false) {
            throw new RuntimeException('Security event record did not return an id.');
        }

        return (int) $id;
    }

    public function listForAccount(int $accountId, int $limit = 50, int $offset = 0): array
    {
        if ($limit < 1 || $limit > self::MAX_LIST_LIMIT) {
            throw new InvalidArgumentException('Security event listing limit must be between 1 and 200.');
        }

        if ($offset < 0 || $offset > self::MAX_LIST_OFFSET) {
            throw new InvalidArgumentException('Security event listing offset must be between 0 and 10000.');
        }

        $statement = $this->pdo->prepare(
            'SELECT id, account_id, canonical_username, event_type, auth_method, ip_address, user_agent, created_at'
            . ' FROM security_events'
            . ' WHERE account_id = ?'
            . ' ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?',
        );
        $statement->bindValue(1, $accountId, PDO::PARAM_INT);
        $statement->bindValue(2, $limit, PDO::PARAM_INT);
        $statement->bindValue(3, $offset, PDO::PARAM_INT);
        $statement->execute();

        $records = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            try {
                $records[] = self::recordFromRow($row);
            } catch (\ValueError) {
                // Unknown event types from newer writers must not break
                // the whole owner listing; skip the unrecognised row.
                continue;
            }
        }

        return $records;
    }

    public function listForAccountAfter(int $accountId, int $limit, ?SecurityEventRecord $cursor = null): array
    {
        if ($limit < 1 || $limit > self::MAX_LIST_LIMIT) {
            throw new InvalidArgumentException('Security event listing limit must be between 1 and 200.');
        }

        $records = [];
        $cursorAt = $cursor?->createdAt;
        $cursorId = $cursor?->id;

        while (count($records) < $limit) {
            $rows = $this->fetchRowsAfter($accountId, $limit, $cursorAt, $cursorId);
            if ($rows === []) {
                break;
            }

            $lastRow = $rows[array_key_last($rows)];
            $cursorAt = self::parseUtc(self::rowString($lastRow, 'created_at'));
            $cursorId = self::rowInt($lastRow, 'id');

            foreach ($rows as $row) {
                try {
                    $records[] = self::recordFromRow($row);
                } catch (\ValueError) {
                    continue;
                }

                if (count($records) === $limit) {
                    break;
                }
            }

            if (count($rows) < $limit) {
                break;
            }
        }

        return $records;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchRowsAfter(
        int $accountId,
        int $limit,
        ?DateTimeImmutable $cursorAt,
        ?int $cursorId,
    ): array {
        $sql = 'SELECT id, account_id, canonical_username, event_type, auth_method, ip_address, user_agent, created_at'
            . ' FROM security_events'
            . ' WHERE account_id = ?';
        $values = [$accountId];
        if ($cursorAt !== null && $cursorId !== null) {
            $sql .= ' AND (created_at < ? OR (created_at = ? AND id < ?))';
            $cursorText = self::formatUtc($cursorAt);
            $values[] = $cursorText;
            $values[] = $cursorText;
            $values[] = $cursorId;
        }
        $sql .= ' ORDER BY created_at DESC, id DESC LIMIT ?';
        $values[] = $limit;

        $statement = $this->pdo->prepare($sql);
        foreach ($values as $index => $value) {
            $statement->bindValue($index + 1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $statement->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }

    public function anonymizeForAccount(int $accountId): int
    {
        $statement = $this->pdo->prepare(
            'UPDATE security_events SET account_id = NULL, canonical_username = NULL, ip_address = NULL, user_agent = NULL'
            . ' WHERE account_id = ?',
        );
        $statement->bindValue(1, $accountId, PDO::PARAM_INT);
        $statement->execute();

        return $statement->rowCount();
    }

    public function purgeExpired(DateTimeImmutable $before): int
    {
        $statement = $this->pdo->prepare(
            'DELETE FROM security_events WHERE created_at < ?',
        );
        $statement->bindValue(1, self::formatUtc($before), PDO::PARAM_STR);
        $statement->execute();

        return $statement->rowCount();
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function recordFromRow(array $row): SecurityEventRecord
    {
        return new SecurityEventRecord(
            id: self::rowInt($row, 'id'),
            accountId: self::rowNullableInt($row, 'account_id'),
            canonicalUsername: self::rowNullableString($row, 'canonical_username'),
            eventType: SecurityEventType::from(self::rowString($row, 'event_type')),
            authMethod: self::rowNullableString($row, 'auth_method'),
            ipAddress: self::rowNullableString($row, 'ip_address'),
            userAgent: self::rowNullableString($row, 'user_agent'),
            createdAt: self::parseUtc(self::rowString($row, 'created_at')),
        );
    }

    private static function normaliseNullable(?string $value, int $maxCodePoints): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);
        if (!mb_check_encoding($trimmed, 'UTF-8')) {
            return null;
        }

        $normalised = mb_substr($trimmed, 0, $maxCodePoints, 'UTF-8');

        return $normalised === '' ? null : $normalised;
    }

    protected static function rowContext(): string
    {
        return 'security event column';
    }
}
