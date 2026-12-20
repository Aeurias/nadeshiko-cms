<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Leaderboard;

use UnexpectedValueException;

/**
 * Typed reads from a PDO characters row.
 *
 * Integer values may arrive as int or as a numeric string, depending
 * on the PDO driver settings, so every read is normalised here.
 */
final class CharacterRow
{
    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function intValue(array $row, string $key): int
    {
        $value = $row[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }

        throw new UnexpectedValueException('Expected an integer value for character column ' . $key . '.');
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function nullableIntValue(array $row, string $key): ?int
    {
        if (!array_key_exists($key, $row)) {
            return null;
        }

        if ($row[$key] === null) {
            return null;
        }

        return self::intValue($row, $key);
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function stringValue(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (is_string($value)) {
            return $value;
        }

        if (is_int($value)) {
            return (string) $value;
        }

        throw new UnexpectedValueException('Expected a string value for character column ' . $key . '.');
    }
}
