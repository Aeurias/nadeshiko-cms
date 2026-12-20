<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use App\App\Http\HealthHandler;
use PDO;
use Throwable;

final class HealthHandlerWiring
{
    /**
     * Every table the application cannot run without: sessions and
     * token_records (001), rate_limit_counters (002), cms_accounts
     * (004), security_events (005), oauth_identities (009),
     * tool_audit (010), site_settings (011), admin_accounts (012),
     * passkey_credentials (013) and passkey_challenges (014).
     *
     * @var list<string>
     */
    private const EXPECTED_TABLES = [
        'sessions',
        'token_records',
        'rate_limit_counters',
        'security_events',
        'cms_accounts',
        'oauth_identities',
        'passkey_credentials',
        'passkey_challenges',
        'admin_accounts',
        'site_settings',
        'tool_audit',
    ];

    public static function create(PDO $cmsPdo): HealthHandler
    {
        return new HealthHandler(
            static function () use ($cmsPdo): bool {
                try {
                    $statement = $cmsPdo->query('SELECT 1');

                    return $statement !== false && $statement->fetchColumn() !== false;
                } catch (Throwable) {
                    return false;
                }
            },
            static function () use ($cmsPdo): bool {
                try {
                    // No applied-migrations table exists, so core
                    // table presence is the migration signal.
                    $placeholders = implode(',', array_fill(0, count(self::EXPECTED_TABLES), '?'));
                    $statement = $cmsPdo->prepare(
                        'SELECT COUNT(*) FROM information_schema.tables'
                        . ' WHERE table_schema = DATABASE() AND table_name IN (' . $placeholders . ')',
                    );
                    if ($statement === false) {
                        return false;
                    }
                    $statement->execute(self::EXPECTED_TABLES);
                    $count = $statement->fetchColumn();

                    return (is_int($count) || is_string($count))
                        && (int) $count === count(self::EXPECTED_TABLES);
                } catch (Throwable) {
                    return false;
                }
            },
        );
    }
}
