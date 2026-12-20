<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Characters;

use InvalidArgumentException;

/**
 * Reads an operator playerbot account list.
 *
 * The file holds one account id per line. Blank lines and lines
 * starting with '#' after trimming are skipped. Any other line
 * must be a positive integer: an invalid line raises an
 * exception that names its line number only, never the line
 * contents.
 */
final class PlayerbotFileReader
{
    /**
     * @return list<int>
     */
    public static function read(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new InvalidArgumentException('Playerbot file is missing or unreadable.');
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new InvalidArgumentException('Playerbot file is missing or unreadable.');
        }

        $ids = [];
        $lineNumber = 0;
        try {
            while (($line = fgets($handle)) !== false) {
                $lineNumber++;
                $trimmed = trim($line);
                if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                    continue;
                }

                $accountId = BotSourceIds::positiveIntOrNull($trimmed);
                if ($accountId === null) {
                    throw new InvalidArgumentException(
                        'Invalid playerbot account id on line ' . $lineNumber . '.',
                    );
                }

                $ids[] = $accountId;
            }
        } finally {
            fclose($handle);
        }

        return BotSourceIds::sortedUniquePositive($ids);
    }
}
