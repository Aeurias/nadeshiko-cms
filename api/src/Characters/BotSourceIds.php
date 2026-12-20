<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Characters;

/**
 * Positive-integer normalisation for bot source ids.
 *
 * SQL rows and operator files both carry ids as ints or digit
 * strings, so one implementation decides what counts as a
 * positive id and returns the sorted unique list every source
 * shares. Oversized digit strings become null instead of
 * overflowing PHP_INT_MAX.
 */
final class BotSourceIds
{
    /**
     * @param list<int> $values
     *
     * @return list<int>
     */
    public static function sortedUniquePositive(array $values): array
    {
        $unique = [];
        foreach ($values as $value) {
            if ($value > 0) {
                $unique[$value] = true;
            }
        }

        $ids = array_keys($unique);
        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    public static function positiveIntOrNull(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (!is_string($value) || preg_match('/\A\d+\z/', $value) !== 1) {
            return null;
        }

        $digits = ltrim($value, '0');
        if ($digits === '') {
            return null;
        }

        $max = (string) PHP_INT_MAX;
        if (
            strlen($digits) > strlen($max)
            || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)
        ) {
            return null;
        }

        return (int) $digits;
    }
}
