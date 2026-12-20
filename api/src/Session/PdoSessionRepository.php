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
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * PDO persistence for sessions in wow_cms.
 *
 * Prepared statements only, one query per method. Column mapping:
 * SessionRecord::$tokenHash to token_hash, $csrfTokenHash to
 * csrf_hash, and $lastActivityAt to last_seen_at. There is no
 * remember column: the longer absolute expiry for remembered
 * sessions is encoded in absolute_expires_at by SessionService.
 *
 * Datetimes are stored as UTC 'Y-m-d H:i:s' strings, matching the
 * DATETIME columns in database/001_identities.sql.
 *
 * database/003_session_listing.sql adds the nullable ip_address
 * and user_agent columns that SessionRecord carries as $ipAddress
 * and $userAgent. Both must be present before this repository is
 * used; an empty string is stored as null, matching legacy rows
 * created before IP and user-agent capture landed.
 *
 * database/007_cms_claim_sessions.sql adds the NOT NULL
 * claim_restricted column, defaulting to 1 so pre-existing
 * sessions fail closed. It must likewise be applied before this
 * repository is used, matching the 003 precedent. There is no
 * tolerance for a missing column: a deploy that runs this code
 * against a database without 007 fails loudly instead of
 * silently dropping the flag.
 */
final class PdoSessionRepository implements SessionRepositoryInterface
{
    use PdoValueMapping;

    private readonly PdoSessionDeleter $deleter;

    public function __construct(
        private readonly PDO $pdo,
    ) {
        $this->deleter = new PdoSessionDeleter($pdo);
    }

    public function create(SessionRecord $record): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO sessions'
            . ' (token_hash, account_id, auth_method, csrf_hash,'
            . ' created_at, last_seen_at, idle_expires_at, absolute_expires_at, step_up_at,'
            . ' ip_address, user_agent, claim_restricted)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        );
        $statement->bindValue(1, $record->tokenHash, PDO::PARAM_STR);
        $statement->bindValue(2, $record->accountId, PDO::PARAM_INT);
        $statement->bindValue(3, $record->authMethod, PDO::PARAM_STR);
        self::bindNullableString($statement, 4, $record->csrfTokenHash);
        $statement->bindValue(5, self::formatUtc($record->createdAt), PDO::PARAM_STR);
        $statement->bindValue(6, self::formatUtc($record->lastActivityAt), PDO::PARAM_STR);
        $statement->bindValue(7, self::formatUtc($record->idleExpiresAt), PDO::PARAM_STR);
        $statement->bindValue(8, self::formatUtc($record->absoluteExpiresAt), PDO::PARAM_STR);
        self::bindNullableDateTime($statement, 9, $record->stepUpAt);
        self::bindNullableString($statement, 10, self::nullableValue($record->ipAddress));
        self::bindNullableString($statement, 11, self::nullableValue($record->userAgent));
        $statement->bindValue(12, $record->claimRestricted ? 1 : 0, PDO::PARAM_INT);
        $statement->execute();
    }

    public function replaceSession(SessionRecord $newRecord, string $oldTokenHash): void
    {
        $this->pdo->beginTransaction();

        try {
            $statement = $this->pdo->prepare(
                'DELETE FROM sessions WHERE token_hash = ?',
            );
            $statement->bindValue(1, $oldTokenHash, PDO::PARAM_STR);
            $statement->execute();

            if ($statement->rowCount() !== 1) {
                throw new RuntimeException('Session to replace was missing.');
            }

            $this->create($newRecord);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $exception;
        }
    }

    public function findByTokenHash(string $tokenHash): ?SessionRecord
    {
        $statement = $this->pdo->prepare(
            'SELECT token_hash, account_id, auth_method, csrf_hash,'
            . ' created_at, last_seen_at, idle_expires_at, absolute_expires_at, step_up_at,'
            . ' ip_address, user_agent, claim_restricted'
            . ' FROM sessions WHERE token_hash = ?',
        );
        $statement->bindValue(1, $tokenHash, PDO::PARAM_STR);
        $statement->execute();

        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return PdoSessionRowMapper::fromRow($row);
    }

    public function listForAccount(int $accountId, int $limit = 20): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Session listing limit must be positive.');
        }

        $now = self::formatUtc(self::nowUtc());
        $statement = $this->pdo->prepare(
            'SELECT token_hash, account_id, auth_method, csrf_hash,'
            . ' created_at, last_seen_at, idle_expires_at, absolute_expires_at, step_up_at,'
            . ' ip_address, user_agent, claim_restricted'
            . ' FROM sessions'
            . ' WHERE account_id = ? AND idle_expires_at > ? AND absolute_expires_at > ?'
            . ' ORDER BY created_at DESC LIMIT ?',
        );
        $statement->bindValue(1, $accountId, PDO::PARAM_INT);
        $statement->bindValue(2, $now, PDO::PARAM_STR);
        $statement->bindValue(3, $now, PDO::PARAM_STR);
        $statement->bindValue(4, $limit, PDO::PARAM_INT);
        $statement->execute();

        $records = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $records[] = PdoSessionRowMapper::fromRow($row);
        }

        return $records;
    }

    public function update(SessionRecord $record): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE sessions SET account_id = ?, auth_method = ?, csrf_hash = ?,'
            . ' created_at = ?, last_seen_at = ?, idle_expires_at = ?,'
            . ' absolute_expires_at = ?, step_up_at = ?, ip_address = ?, user_agent = ?,'
            . ' claim_restricted = ?'
            . ' WHERE token_hash = ?',
        );
        $statement->bindValue(1, $record->accountId, PDO::PARAM_INT);
        $statement->bindValue(2, $record->authMethod, PDO::PARAM_STR);
        self::bindNullableString($statement, 3, $record->csrfTokenHash);
        $statement->bindValue(4, self::formatUtc($record->createdAt), PDO::PARAM_STR);
        $statement->bindValue(5, self::formatUtc($record->lastActivityAt), PDO::PARAM_STR);
        $statement->bindValue(6, self::formatUtc($record->idleExpiresAt), PDO::PARAM_STR);
        $statement->bindValue(7, self::formatUtc($record->absoluteExpiresAt), PDO::PARAM_STR);
        self::bindNullableDateTime($statement, 8, $record->stepUpAt);
        self::bindNullableString($statement, 9, self::nullableValue($record->ipAddress));
        self::bindNullableString($statement, 10, self::nullableValue($record->userAgent));
        $statement->bindValue(11, $record->claimRestricted ? 1 : 0, PDO::PARAM_INT);
        $statement->bindValue(12, $record->tokenHash, PDO::PARAM_STR);
        $statement->execute();
    }

    public function setClaimRestricted(string $tokenHash, bool $restricted): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE sessions SET claim_restricted = ? WHERE token_hash = ?',
        );
        $statement->bindValue(1, $restricted ? 1 : 0, PDO::PARAM_INT);
        $statement->bindValue(2, $tokenHash, PDO::PARAM_STR);
        $statement->execute();
    }

    public function touchSession(string $tokenHash, DateTimeImmutable $idleExpiresAt, DateTimeImmutable $now): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE sessions SET idle_expires_at = ?, last_seen_at = ?'
            . ' WHERE token_hash = ? AND idle_expires_at > ? AND absolute_expires_at > ?',
        );
        $statement->bindValue(1, self::formatUtc($idleExpiresAt), PDO::PARAM_STR);
        $statement->bindValue(2, self::formatUtc($now), PDO::PARAM_STR);
        $statement->bindValue(3, $tokenHash, PDO::PARAM_STR);
        $statement->bindValue(4, self::formatUtc($now), PDO::PARAM_STR);
        $statement->bindValue(5, self::formatUtc($now), PDO::PARAM_STR);
        $statement->execute();

        if ($statement->rowCount() === 1) {
            return true;
        }

        $exists = $this->pdo->prepare(
            'SELECT 1 FROM sessions'
            . ' WHERE token_hash = ? AND idle_expires_at > ? AND absolute_expires_at > ?',
        );
        $exists->bindValue(1, $tokenHash, PDO::PARAM_STR);
        $exists->bindValue(2, self::formatUtc($now), PDO::PARAM_STR);
        $exists->bindValue(3, self::formatUtc($now), PDO::PARAM_STR);
        $exists->execute();

        return $exists->fetchColumn() !== false;
    }

    public function deleteByTokenHash(string $tokenHash): void
    {
        $this->deleter->deleteByTokenHash($tokenHash);
    }

    public function deleteAllForAccount(int $accountId, ?string $exceptTokenHash): void
    {
        $this->deleter->deleteAllForAccount($accountId, $exceptTokenHash);
    }

    public function deleteOthersForAccount(int $accountId, string $exceptTokenHash): void
    {
        $this->deleter->deleteOthersForAccount($accountId, $exceptTokenHash);
    }

    public function deleteExpired(DateTimeImmutable $now): int
    {
        return $this->deleter->deleteExpired($now);
    }

    private static function nullableValue(?string $value): ?string
    {
        return $value === '' ? null : $value;
    }

    protected static function rowContext(): string
    {
        return 'session column';
    }
}
