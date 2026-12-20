<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Database;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOStatement;
use UnexpectedValueException;

/**
 * Shared row mapping, UTC handling and value binding for PDO adapters.
 *
 * Each adapter names its own context so exception messages keep pointing
 * at the table family that produced the unexpected row value.
 */
trait PdoValueMapping
{
    abstract protected static function rowContext(): string;

    private static function bindNullableString(PDOStatement $statement, int $position, ?string $value): void
    {
        if ($value === null) {
            $statement->bindValue($position, null, PDO::PARAM_NULL);

            return;
        }

        $statement->bindValue($position, $value, PDO::PARAM_STR);
    }

    private static function bindNullableInt(PDOStatement $statement, int $position, ?int $value): void
    {
        if ($value === null) {
            $statement->bindValue($position, null, PDO::PARAM_NULL);

            return;
        }

        $statement->bindValue($position, $value, PDO::PARAM_INT);
    }

    private static function bindNullableDateTime(
        PDOStatement $statement,
        int $position,
        ?DateTimeImmutable $value,
    ): void {
        if ($value === null) {
            $statement->bindValue($position, null, PDO::PARAM_NULL);

            return;
        }

        $statement->bindValue($position, self::formatUtc($value), PDO::PARAM_STR);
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

        throw new UnexpectedValueException(
            'Expected a string value for ' . self::rowContext() . ' ' . $key . '.',
        );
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

        throw new UnexpectedValueException(
            'Expected an integer value for ' . self::rowContext() . ' ' . $key . '.',
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function rowNullableInt(array $row, string $key): ?int
    {
        $value = $row[$key] ?? null;
        if ($value === null) {
            return null;
        }

        return self::rowInt($row, $key);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function rowBool(array $row, string $key): bool
    {
        $value = $row[$key] ?? null;
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return $value !== 0;
        }

        if (is_string($value) && is_numeric($value)) {
            return (int) $value !== 0;
        }

        throw new UnexpectedValueException(
            'Expected a boolean value for ' . self::rowContext() . ' ' . $key . '.',
        );
    }
}
