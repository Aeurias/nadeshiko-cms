<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Database;

use PDO;
use RuntimeException;
use Throwable;

/**
 * PDO connections built from environment variables.
 *
 * Primary variable names are DB_CMS_HOST, DB_CMS_PORT, DB_CMS_NAME,
 * DB_CMS_USER and DB_CMS_PASS for the CMS database, the same
 * DB_ACORE_AUTH_* names for the game auth database, and the same
 * DB_ACORE_CHARACTERS_* names for the game characters database. The legacy
 * DB_INDEXES_* names and DB_CMS_PASS-style fallbacks stay as
 * secondary names so the existing single-host deployment keeps
 * working; the primary name wins whenever it is set.
 *
 * The default fetch mode is left untouched on purpose. Call sites
 * must pass an explicit fetch mode such as PDO::FETCH_ASSOC.
 */
final class ConnectionFactory
{
    public static function createCmsConnection(): PDO
    {
        return self::createConnection(
            ['DB_CMS_HOST', 'DB_INDEXES_HOST'],
            ['DB_CMS_PORT', 'DB_INDEXES_PORT'],
            ['DB_CMS_NAME'],
            ['DB_CMS_USER', 'DB_INDEXES_USER'],
            ['DB_CMS_PASS', 'DB_CMS_PASSWORD', 'DB_INDEXES_PASSWORD'],
            'CMS database',
        );
    }

    public static function createAcoreAuthConnection(): PDO
    {
        return self::createConnection(
            ['DB_ACORE_AUTH_HOST', 'DB_CMS_HOST', 'DB_INDEXES_HOST'],
            ['DB_ACORE_AUTH_PORT', 'DB_CMS_PORT', 'DB_INDEXES_PORT'],
            ['DB_ACORE_AUTH_NAME'],
            ['DB_ACORE_AUTH_USER', 'DB_CMS_USER', 'DB_INDEXES_USER'],
            ['DB_ACORE_AUTH_PASS', 'DB_ACORE_AUTH_PASSWORD', 'DB_CMS_PASS', 'DB_CMS_PASSWORD', 'DB_INDEXES_PASSWORD'],
            'acore_auth database',
        );
    }

    public static function createAcoreCharactersConnection(): PDO
    {
        return self::createConnection(
            ['DB_ACORE_CHARACTERS_HOST', 'DB_CMS_HOST', 'DB_INDEXES_HOST'],
            ['DB_ACORE_CHARACTERS_PORT', 'DB_CMS_PORT', 'DB_INDEXES_PORT'],
            ['DB_ACORE_CHARACTERS_NAME'],
            ['DB_ACORE_CHARACTERS_USER', 'DB_CMS_USER', 'DB_INDEXES_USER'],
            ['DB_ACORE_CHARACTERS_PASS', 'DB_ACORE_CHARACTERS_PASSWORD', 'DB_CMS_PASS', 'DB_CMS_PASSWORD', 'DB_INDEXES_PASSWORD'],
            'acore_characters database',
        );
    }

    public static function createAcoreWorldConnection(): PDO
    {
        return self::createConnection(
            ['DB_ACORE_WORLD_HOST', 'DB_ACORE_CHARACTERS_HOST', 'DB_CMS_HOST', 'DB_INDEXES_HOST'],
            ['DB_ACORE_WORLD_PORT', 'DB_ACORE_CHARACTERS_PORT', 'DB_CMS_PORT', 'DB_INDEXES_PORT'],
            ['DB_ACORE_WORLD_NAME'],
            ['DB_ACORE_WORLD_USER', 'DB_ACORE_CHARACTERS_USER', 'DB_CMS_USER', 'DB_INDEXES_USER'],
            ['DB_ACORE_WORLD_PASS', 'DB_ACORE_WORLD_PASSWORD', 'DB_ACORE_CHARACTERS_PASS', 'DB_ACORE_CHARACTERS_PASSWORD', 'DB_CMS_PASS', 'DB_CMS_PASSWORD', 'DB_INDEXES_PASSWORD'],
            'acore_world database',
        );
    }

    /**
     * @param list<string> $hostNames
     * @param list<string> $portNames
     * @param list<string> $nameNames
     * @param list<string> $userNames
     * @param list<string> $passNames
     */
    private static function createConnection(
        array $hostNames,
        array $portNames,
        array $nameNames,
        array $userNames,
        array $passNames,
        string $label,
    ): PDO {
        $host = self::requiredValue($hostNames, $label);
        $database = self::requiredValue($nameNames, $label);
        $user = self::requiredValue($userNames, $label);
        $port = self::validatedPort(self::envValue($portNames) ?? '3306', $label);
        $password = self::envValue($passNames) ?? '';

        $dsn = 'mysql:host=' . $host
            . ';port=' . $port
            . ';dbname=' . $database
            . ';charset=utf8mb4';

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ];
        // Reusing the connection across requests saves the ~40 ms
        // handshake on every page. Off unless asked for, because a
        // persistent connection keeps whatever state a request leaves.
        $persistent = self::envValue(['DB_PERSISTENT']) === '1';
        if ($persistent) {
            $options[PDO::ATTR_PERSISTENT] = true;
        }

        $pdo = new PDO($dsn, $user, $password, $options);
        if ($persistent) {
            self::discardLeftoverTransaction($pdo);
        }

        return $pdo;
    }

    /**
     * Roll back a transaction a previous request on a persistent
     * connection may have left open. PDO cannot see a server-side
     * transaction through a fresh wrapper, so the rollback runs
     * unconditionally and any error (no transaction active on some
     * drivers) is ignored.
     */
    private static function discardLeftoverTransaction(PDO $pdo): void
    {
        try {
            $pdo->exec('ROLLBACK');
        } catch (Throwable) {
        }
    }

    private static function validatedPort(string $port, string $label): int
    {
        $port = trim($port);
        if ($port === '') {
            return 3306;
        }

        if (preg_match('/\A\d+\z/', $port) !== 1) {
            throw new RuntimeException('Invalid port configuration for the ' . $label . '.');
        }

        $portNumber = (int) $port;
        if ($portNumber < 1 || $portNumber > 65535) {
            throw new RuntimeException('Invalid port configuration for the ' . $label . '.');
        }

        return $portNumber;
    }

    /**
     * @param list<string> $names
     */
    private static function requiredValue(array $names, string $label): string
    {
        $value = self::envValue($names);
        if ($value === null || $value === '') {
            throw new RuntimeException(
                'Missing configuration for the ' . $label . ': set one of ' . implode(', ', $names) . '.',
            );
        }

        return $value;
    }

    /**
     * @param list<string> $names
     */
    private static function envValue(array $names): ?string
    {
        foreach ($names as $name) {
            // An explicitly blank value (common in copied .env files) must
            // not shadow a populated fallback name.
            $value = getenv($name);
            if (is_string($value) && trim($value) !== '') {
                return $value;
            }

            $envValue = $_ENV[$name] ?? null;
            if (is_string($envValue) && trim($envValue) !== '') {
                return $envValue;
            }

            $serverValue = $_SERVER[$name] ?? null;
            if (is_string($serverValue) && trim($serverValue) !== '') {
                return $serverValue;
            }
        }

        return null;
    }
}
