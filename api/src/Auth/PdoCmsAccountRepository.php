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
use PDOException;
use RuntimeException;
use Throwable;

/**
 * PDO persistence for cms_accounts in wow_cms.
 *
 * Prepared statements only, one query per method except
 * promoteVerifiedEmail(), which runs its check and update in one
 * transaction. Datetimes are stored as UTC 'Y-m-d H:i:s' strings,
 * matching the DATETIME columns in database/004_cms_accounts.sql;
 * updated_at is left to the TIMESTAMP default.
 */
final class PdoCmsAccountRepository implements CmsAccountRepositoryInterface
{
    use PdoValueMapping;

    public function __construct(
        private readonly PDO $pdo,
    ) {
    }

    public function findByAccountId(int $accountId): ?CmsAccountRecord
    {
        $statement = $this->pdo->prepare(
            'SELECT id, account_id, source, email, pending_email,'
            . ' email_verified_at, verified_email, created_at, claimed_at,'
            . ' last_login_at, updated_at'
            . ' FROM cms_accounts WHERE account_id = ?',
        );
        $statement->bindValue(1, $accountId, PDO::PARAM_INT);
        $statement->execute();

        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return self::recordFromRow($row);
    }

    public function ensureForAccount(int $accountId, CmsAccountSource $source): CmsAccountRecord
    {
        $statement = $this->pdo->prepare(
            'INSERT IGNORE INTO cms_accounts (account_id, source, created_at)'
            . ' VALUES (?, ?, ?)',
        );
        $statement->bindValue(1, $accountId, PDO::PARAM_INT);
        $statement->bindValue(2, $source->value, PDO::PARAM_STR);
        $statement->bindValue(3, self::formatUtc(self::nowUtc()), PDO::PARAM_STR);
        $statement->execute();

        $record = $this->findByAccountId($accountId);
        if ($record === null) {
            throw new RuntimeException('CMS account ensure did not create a row.');
        }

        return $record;
    }

    public function findByVerifiedEmail(string $email): ?CmsAccountRecord
    {
        $statement = $this->pdo->prepare(
            'SELECT id, account_id, source, email, pending_email,'
            . ' email_verified_at, verified_email, created_at, claimed_at,'
            . ' last_login_at, updated_at'
            . ' FROM cms_accounts WHERE verified_email = ?',
        );
        $statement->bindValue(1, $email, PDO::PARAM_STR);
        $statement->execute();

        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return self::recordFromRow($row);
    }

    public function savePendingEmail(int $accountId, string $email): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE cms_accounts SET pending_email = ? WHERE account_id = ?',
        );
        $statement->bindValue(1, $email, PDO::PARAM_STR);
        $statement->bindValue(2, $accountId, PDO::PARAM_INT);
        $statement->execute();
    }

    public function promoteVerifiedEmail(
        int $accountId,
        string $email,
        DateTimeImmutable $now,
    ): bool {
        $nowString = self::formatUtc($now);

        $this->pdo->beginTransaction();

        try {
            $holderStatement = $this->pdo->prepare(
                'SELECT account_id FROM cms_accounts'
                . ' WHERE verified_email = ? FOR UPDATE',
            );
            $holderStatement->bindValue(1, $email, PDO::PARAM_STR);
            $holderStatement->execute();
            $holderRow = $holderStatement->fetch(PDO::FETCH_ASSOC);
            if (
                $holderRow !== false
                && self::rowInt($holderRow, 'account_id') !== $accountId
            ) {
                $this->pdo->rollBack();

                return false;
            }

            $accountStatement = $this->pdo->prepare(
                'SELECT account_id FROM cms_accounts'
                . ' WHERE account_id = ? FOR UPDATE',
            );
            $accountStatement->bindValue(1, $accountId, PDO::PARAM_INT);
            $accountStatement->execute();
            if ($accountStatement->fetch(PDO::FETCH_ASSOC) === false) {
                $this->pdo->rollBack();

                return false;
            }

            $statement = $this->pdo->prepare(
                'UPDATE cms_accounts'
                . ' SET email = ?, pending_email = NULL, email_verified_at = ?,'
                . ' claimed_at = COALESCE(claimed_at, ?)'
                . ' WHERE account_id = ?',
            );
            $statement->bindValue(1, $email, PDO::PARAM_STR);
            $statement->bindValue(2, $nowString, PDO::PARAM_STR);
            $statement->bindValue(3, $nowString, PDO::PARAM_STR);
            $statement->bindValue(4, $accountId, PDO::PARAM_INT);
            $statement->execute();

            $this->pdo->commit();

            return true;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            // A concurrent promotion of the same verified address can
            // win the unique generated column between our check and
            // update. That is the duplicate outcome, not an error.
            if ($exception instanceof PDOException && (string) $exception->getCode() === '23000') {
                return false;
            }

            throw $exception;
        }
    }

    public function deleteForAccount(int $accountId): void
    {
        $statement = $this->pdo->prepare('DELETE FROM cms_accounts WHERE account_id = ?');
        $statement->bindValue(1, $accountId, PDO::PARAM_INT);
        $statement->execute();
    }

    public function touchLogin(int $accountId, DateTimeImmutable $now): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE cms_accounts SET last_login_at = ? WHERE account_id = ?',
        );
        $statement->bindValue(1, self::formatUtc($now), PDO::PARAM_STR);
        $statement->bindValue(2, $accountId, PDO::PARAM_INT);
        $statement->execute();
    }

    public function clearPendingEmail(int $accountId): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE cms_accounts SET pending_email = NULL WHERE account_id = ?',
        );
        $statement->bindValue(1, $accountId, PDO::PARAM_INT);
        $statement->execute();
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function recordFromRow(array $row): CmsAccountRecord
    {
        $emailVerifiedAt = self::rowNullableString($row, 'email_verified_at');
        $claimedAt = self::rowNullableString($row, 'claimed_at');
        $lastLoginAt = self::rowNullableString($row, 'last_login_at');

        return new CmsAccountRecord(
            id: self::rowInt($row, 'id'),
            accountId: self::rowInt($row, 'account_id'),
            source: CmsAccountSource::from(self::rowString($row, 'source')),
            email: self::rowNullableString($row, 'email'),
            pendingEmail: self::rowNullableString($row, 'pending_email'),
            emailVerifiedAt: $emailVerifiedAt === null
                ? null
                : self::parseUtc($emailVerifiedAt),
            verifiedEmail: self::rowNullableString($row, 'verified_email'),
            createdAt: self::parseUtc(self::rowString($row, 'created_at')),
            claimedAt: $claimedAt === null ? null : self::parseUtc($claimedAt),
            lastLoginAt: $lastLoginAt === null ? null : self::parseUtc($lastLoginAt),
            updatedAt: self::parseUtc(self::rowString($row, 'updated_at')),
        );
    }

    protected static function rowContext(): string
    {
        return 'CMS account column';
    }
}
