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
use Throwable;

/**
 * PDO persistence for passkey_challenges in wow_cms.
 *
 * Prepared statements only, standard SQL that also runs on
 * SQLite for the unit tests. consume() selects and deletes
 * inside one transaction and returns the consumed record
 * only when the delete removed exactly the selected row, so
 * a challenge can finish at most one ceremony. Datetimes are
 * stored as UTC 'Y-m-d H:i:s' strings, matching
 * database/014.
 */
final class PdoPasskeyChallengeRepository implements PasskeyChallengeRepositoryInterface
{
    use PdoValueMapping;

    public function __construct(
        private readonly PDO $pdo,
    ) {
    }

    public function save(
        ?int $accountId,
        string $purpose,
        string $challenge,
        DateTimeImmutable $expiresAt,
    ): void {
        $statement = $this->pdo->prepare(
            'INSERT INTO passkey_challenges (account_id, purpose, challenge, expires_at, created_at)'
            . ' VALUES (?, ?, ?, ?, ?)',
        );
        $statement->bindValue(1, $accountId, $accountId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $statement->bindValue(2, $purpose, PDO::PARAM_STR);
        $statement->bindValue(3, $challenge, PDO::PARAM_LOB);
        $statement->bindValue(4, self::formatUtc($expiresAt), PDO::PARAM_STR);
        $statement->bindValue(5, self::formatUtc(self::nowUtc()), PDO::PARAM_STR);
        $statement->execute();
    }

    public function consume(
        string $challenge,
        string $purpose,
        DateTimeImmutable $now,
    ): ?PasskeyChallengeRecord {
        $this->pdo->beginTransaction();

        try {
            $statement = $this->pdo->prepare(
                'SELECT id, account_id, purpose, challenge, created_at, expires_at'
                . ' FROM passkey_challenges WHERE challenge = ? AND purpose = ?',
            );
            $statement->bindValue(1, $challenge, PDO::PARAM_LOB);
            $statement->bindValue(2, $purpose, PDO::PARAM_STR);
            $statement->execute();

            $row = $statement->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                $this->pdo->commit();

                return null;
            }

            $record = self::recordFromRow($row);

            $delete = $this->pdo->prepare('DELETE FROM passkey_challenges WHERE id = ?');
            $delete->bindValue(1, $record->id, PDO::PARAM_INT);
            $delete->execute();

            if ($delete->rowCount() !== 1) {
                throw new RuntimeException('Passkey challenge consume did not delete exactly one row.');
            }

            $this->pdo->commit();

            return $now < $record->expiresAt ? $record : null;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $exception;
        }
    }

    public function deleteExpired(DateTimeImmutable $now): int
    {
        $statement = $this->pdo->prepare(
            'DELETE FROM passkey_challenges WHERE expires_at <= ?',
        );
        $statement->bindValue(1, self::formatUtc($now), PDO::PARAM_STR);
        $statement->execute();

        return $statement->rowCount();
    }

    public function deleteForAccount(int $accountId): int
    {
        $statement = $this->pdo->prepare(
            'DELETE FROM passkey_challenges WHERE account_id = ?',
        );
        $statement->bindValue(1, $accountId, PDO::PARAM_INT);
        $statement->execute();

        return $statement->rowCount();
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function recordFromRow(array $row): PasskeyChallengeRecord
    {
        $accountId = $row['account_id'] ?? null;

        return new PasskeyChallengeRecord(
            id: self::rowInt($row, 'id'),
            accountId: $accountId === null ? null : self::rowInt($row, 'account_id'),
            purpose: self::rowString($row, 'purpose'),
            challenge: self::rowString($row, 'challenge'),
            createdAt: self::parseUtc(self::rowString($row, 'created_at')),
            expiresAt: self::parseUtc(self::rowString($row, 'expires_at')),
        );
    }

    protected static function rowContext(): string
    {
        return 'passkey challenge column';
    }
}
