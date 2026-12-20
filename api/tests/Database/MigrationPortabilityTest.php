<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Database;

use PHPUnit\Framework\TestCase;

/**
 * The migrations must run on MariaDB 11.4 and MySQL 8.0.
 *
 * MySQL 8.0 rejects several MariaDB-only forms (ALTER ... IF NOT
 * EXISTS, RETURNING, sequences and JSON_TABLE). CREATE TABLE IF
 * NOT EXISTS and ON DUPLICATE KEY UPDATE are shared and stay
 * allowed. Comments are stripped before matching, so the files
 * may still explain the portability choice in prose.
 */
final class MigrationPortabilityTest extends TestCase
{
    public function testMigrationsUseOnlySyntaxSharedByMariaDbAndMySql(): void
    {
        $files = glob(dirname(__DIR__, 2) . '/database/*.sql');
        self::assertNotFalse($files);
        self::assertNotSame([], $files);

        $mariaDbOnlyPatterns = [
            'ADD COLUMN IF NOT EXISTS' => '/\bADD\s+COLUMN\s+IF\s+NOT\s+EXISTS\b/i',
            'ADD INDEX IF NOT EXISTS' => '/\bADD\s+(?:INDEX|KEY)\s+IF\s+NOT\s+EXISTS\b/i',
            'DROP INDEX IF EXISTS' => '/\bDROP\s+INDEX\s+IF\s+EXISTS\b/i',
            'RETURNING' => '/\bRETURNING\b/i',
            'JSON_TABLE' => '/\bJSON_TABLE\s*\(/i',
            'CREATE SEQUENCE' => '/\bCREATE\s+SEQUENCE\b/i',
        ];

        foreach ($files as $file) {
            $sql = file_get_contents($file);
            self::assertIsString($sql);

            $withoutComments = preg_replace('/^\s*--.*$/m', '', $sql);
            self::assertIsString($withoutComments);

            foreach ($mariaDbOnlyPatterns as $construct => $pattern) {
                self::assertDoesNotMatchRegularExpression(
                    $pattern,
                    $withoutComments,
                    basename($file) . ' must not use MariaDB-only ' . $construct . '.',
                );
            }
        }
    }
}
