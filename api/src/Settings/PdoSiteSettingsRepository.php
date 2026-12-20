<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Settings;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;
use UnexpectedValueException;

/**
 * PDO persistence for site_settings in wow_cms.
 *
 * Prepared statements only, one query per method. Datetimes
 * are stored as UTC 'Y-m-d H:i:s' strings, matching the
 * DATETIME columns in database/011_site_settings.sql.
 * MariaDB upserts with ON DUPLICATE KEY UPDATE.
 */
final class PdoSiteSettingsRepository implements SiteSettingsBulkRepositoryInterface
{
    public function __construct(
        private readonly PDO $pdo,
    ) {
    }

    public function get(string $key): ?SiteSettingRecord
    {
        $statement = $this->pdo->prepare(
            'SELECT setting_key, is_secret, value_text, updated_at'
            . ' FROM site_settings'
            . ' WHERE setting_key = ?',
        );
        $statement->bindValue(1, $key, PDO::PARAM_STR);
        $statement->execute();

        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return self::recordFromRow($row);
    }

    public function put(string $key, string $valueText, bool $isSecret, DateTimeImmutable $now): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO site_settings (setting_key, is_secret, value_text, updated_at)'
            . ' VALUES (?, ?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE'
            . ' is_secret = VALUES(is_secret),'
            . ' value_text = VALUES(value_text),'
            . ' updated_at = VALUES(updated_at)',
        );
        $statement->bindValue(1, $key, PDO::PARAM_STR);
        $statement->bindValue(2, $isSecret ? 1 : 0, PDO::PARAM_INT);
        $statement->bindValue(3, $valueText, PDO::PARAM_STR);
        $statement->bindValue(4, self::formatUtc($now), PDO::PARAM_STR);
        $statement->execute();
    }

    /**
     * @param list<SiteSettingRecord> $records
     */
    public function saveAll(array $records): void
    {
        if ($records === []) {
            return;
        }

        $placeholders = implode(', ', array_fill(0, count($records), '(?, ?, ?, ?)'));
        $statement = $this->pdo->prepare(
            'INSERT INTO site_settings (setting_key, is_secret, value_text, updated_at)'
            . ' VALUES ' . $placeholders
            . ' ON DUPLICATE KEY UPDATE'
            . ' is_secret = VALUES(is_secret),'
            . ' value_text = VALUES(value_text),'
            . ' updated_at = VALUES(updated_at)',
        );

        $this->pdo->beginTransaction();

        try {
            $position = 1;
            foreach ($records as $record) {
                $statement->bindValue($position++, $record->key, PDO::PARAM_STR);
                $statement->bindValue($position++, $record->isSecret ? 1 : 0, PDO::PARAM_INT);
                $statement->bindValue($position++, $record->valueText, PDO::PARAM_STR);
                $statement->bindValue($position++, self::formatUtc($record->updatedAt), PDO::PARAM_STR);
            }

            $statement->execute();
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $exception;
        }
    }

    public function delete(string $key): void
    {
        $statement = $this->pdo->prepare('DELETE FROM site_settings WHERE setting_key = ?');
        $statement->bindValue(1, $key, PDO::PARAM_STR);
        $statement->execute();
    }

    public function keys(): array
    {
        $statement = $this->pdo->prepare(
            'SELECT setting_key FROM site_settings ORDER BY setting_key ASC',
        );
        $statement->execute();

        $keys = [];
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            $keys[] = self::rowString($row, 'setting_key');
        }

        return $keys;
    }

    public function listAll(): array
    {
        $statement = $this->pdo->prepare(
            'SELECT setting_key, is_secret, value_text, updated_at'
            . ' FROM site_settings'
            . ' ORDER BY setting_key ASC',
        );
        $statement->execute();

        $records = [];
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            $records[] = self::recordFromRow($row);
        }

        return $records;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function recordFromRow(array $row): SiteSettingRecord
    {
        return new SiteSettingRecord(
            key: self::rowString($row, 'setting_key'),
            isSecret: self::rowBool($row, 'is_secret'),
            valueText: self::rowString($row, 'value_text'),
            updatedAt: self::parseUtc(self::rowString($row, 'updated_at')),
        );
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

        throw new UnexpectedValueException('Expected a string value for setting column ' . $key . '.');
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function rowBool(array $row, string $key): bool
    {
        $value = $row[$key] ?? null;
        if (is_int($value)) {
            return $value === 1;
        }

        if (is_string($value) && is_numeric($value)) {
            return (int) $value === 1;
        }

        if (is_bool($value)) {
            return $value;
        }

        throw new UnexpectedValueException('Expected a boolean value for setting column ' . $key . '.');
    }
}
