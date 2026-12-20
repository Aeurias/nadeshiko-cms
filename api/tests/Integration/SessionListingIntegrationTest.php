<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Database\ConnectionFactory;
use App\Session\PdoSessionRepository;
use App\Session\SessionRecord;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Live proof for session listing and revoke-others.
 *
 * Skipped unless RUN_DB_INTEGRATION=1. Connects through
 * ConnectionFactory to the local wow_cms database, applies
 * database/001_identities.sql and, when the composite index is
 * absent, database/003_session_listing.sql. The ALTER migration
 * runs once because the shared test database keeps schema from
 * earlier runs. The test creates and deletes its own rows for a
 * fake account id only. There is no foreign key to acore_auth,
 * so no game account row is needed.
 */
final class SessionListingIntegrationTest extends TestCase
{
    public function testListForAccountAndDeleteOthersForAccount(): void
    {
        if (getenv('RUN_DB_INTEGRATION') !== '1') {
            self::markTestSkipped('Set RUN_DB_INTEGRATION=1 to run the database integration test.');
        }

        $this->applyLocalTestDatabaseDefaults();

        $cmsPdo = ConnectionFactory::createCmsConnection();
        $this->applySchema($cmsPdo);

        $suffix = bin2hex(random_bytes(8));
        $accountId = random_int(1_800_000_000, 2_100_000_000);
        $now = self::nowUtcTruncatedToSeconds();

        $olderTokenHash = hash('sha256', 'session-listing-older-' . $suffix);
        $newerTokenHash = hash('sha256', 'session-listing-newer-' . $suffix);
        $expiredTokenHash = hash('sha256', 'session-listing-expired-' . $suffix);

        try {
            $this->deleteRowsForAccount($cmsPdo, $accountId);

            $sessions = new PdoSessionRepository($cmsPdo);
            $sessions->create(self::record(
                $olderTokenHash,
                $accountId,
                $now->modify('-1200 seconds'),
                $now->modify('+14400 seconds'),
            ));
            $sessions->create(self::record(
                $newerTokenHash,
                $accountId,
                $now->modify('-60 seconds'),
                $now->modify('+14400 seconds'),
            ));
            // Newest row, but already idle-expired: listing must drop it.
            $sessions->create(self::record(
                $expiredTokenHash,
                $accountId,
                $now->modify('-30 seconds'),
                $now->modify('-10 seconds'),
            ));

            $listed = $sessions->listForAccount($accountId);
            self::assertSame(
                [$newerTokenHash, $olderTokenHash],
                array_map(static fn (SessionRecord $record): string => $record->tokenHash, $listed),
                'Listing must be newest first and exclude the expired session.',
            );

            $limited = $sessions->listForAccount($accountId, 1);
            self::assertSame(
                [$newerTokenHash],
                array_map(static fn (SessionRecord $record): string => $record->tokenHash, $limited),
                'Listing limit must keep only the newest session.',
            );

            $this->assertListingColumnsAndIndex($cmsPdo, $newerTokenHash);

            $sessions->deleteOthersForAccount($accountId, $newerTokenHash);
            self::assertNotNull(
                $sessions->findByTokenHash($newerTokenHash),
                'The excepted session must survive deleteOthersForAccount.',
            );
            self::assertNull($sessions->findByTokenHash($olderTokenHash));
            self::assertNull($sessions->findByTokenHash($expiredTokenHash));
            self::assertSame(
                [$newerTokenHash],
                array_map(
                    static fn (SessionRecord $record): string => $record->tokenHash,
                    $sessions->listForAccount($accountId),
                ),
                'Only the excepted session must remain listed.',
            );
        } finally {
            $this->deleteRowsForAccountQuietly($cmsPdo, $accountId);
        }
    }

    /**
     * Fill unset DB_CMS_* variables with the local test stack
     * values, and pin the database name to wow_cms. Mirrors
     * PdoRepositoriesIntegrationTest: the app container default
     * names do not exist in the local MariaDB container, while
     * explicit CI values for host and credentials still win.
     */
    private function applyLocalTestDatabaseDefaults(): void
    {
        $defaults = [
            'DB_CMS_HOST' => 'db',
            'DB_CMS_PORT' => '3306',
            'DB_CMS_USER' => 'wow_cms_dev',
            'DB_CMS_PASS' => 'dev-only-change-me',
        ];

        foreach ($defaults as $name => $value) {
            $current = getenv($name);
            if ($current === false || $current === '') {
                putenv($name . '=' . $value);
                $_ENV[$name] = $value;
                $_SERVER[$name] = $value;
            }
        }

        putenv('DB_CMS_NAME=wow_cms');
        $_ENV['DB_CMS_NAME'] = 'wow_cms';
        $_SERVER['DB_CMS_NAME'] = 'wow_cms';
    }

    private function applySchema(PDO $cmsPdo): void
    {
        $this->applyMigration($cmsPdo, '001_identities.sql');

        // 003 is plain ALTER TABLE DDL, so it cannot run twice.
        // Apply it only when the shared test database does not
        // already carry its composite index.
        if (!$this->indexExists($cmsPdo, 'sessions', 'idx_account_created')) {
            $this->applyMigration($cmsPdo, '003_session_listing.sql');
        }
    }

    private function applyMigration(PDO $cmsPdo, string $fileName): void
    {
        $schemaPath = dirname(__DIR__, 2) . '/database/' . $fileName;
        $schema = file_get_contents($schemaPath);
        if ($schema === false) {
            self::fail('Could not read a schema file at ' . $schemaPath . '.');
        }

        $executed = $cmsPdo->exec($schema);
        self::assertNotFalse($executed, 'Applying ' . $fileName . ' failed.');
    }

    private function indexExists(PDO $cmsPdo, string $table, string $index): bool
    {
        $statement = $cmsPdo->prepare(
            'SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?',
        );
        $statement->bindValue(1, $table, PDO::PARAM_STR);
        $statement->bindValue(2, $index, PDO::PARAM_STR);
        $statement->execute();

        return (int) $statement->fetchColumn() > 0;
    }

    private function assertListingColumnsAndIndex(PDO $cmsPdo, string $newerTokenHash): void
    {
        // SessionRecord does not carry ip_address or user_agent
        // yet, so this writes them directly to prove the 003
        // columns exist and hold values for the later projection.
        $statement = $cmsPdo->prepare(
            'UPDATE sessions SET ip_address = ?, user_agent = ? WHERE token_hash = ?',
        );
        $statement->bindValue(1, '203.0.113.10', PDO::PARAM_STR);
        $statement->bindValue(2, 'SessionListingTest/1.0', PDO::PARAM_STR);
        $statement->bindValue(3, $newerTokenHash, PDO::PARAM_STR);
        $statement->execute();
        self::assertSame(1, $statement->rowCount());

        $statement = $cmsPdo->prepare(
            'SELECT ip_address, user_agent FROM sessions WHERE token_hash = ?',
        );
        $statement->bindValue(1, $newerTokenHash, PDO::PARAM_STR);
        $statement->execute();
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertSame('203.0.113.10', $row['ip_address'] ?? null);
        self::assertSame('SessionListingTest/1.0', $row['user_agent'] ?? null);

        $statement = $cmsPdo->prepare(
            "SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS"
            . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sessions'"
            . " AND INDEX_NAME = 'idx_account_created'",
        );
        $statement->execute();
        self::assertSame('idx_account_created', $statement->fetchColumn());
    }

    private function deleteRowsForAccount(PDO $cmsPdo, int $accountId): void
    {
        $statement = $cmsPdo->prepare('DELETE FROM sessions WHERE account_id = ?');
        $statement->bindValue(1, $accountId, PDO::PARAM_INT);
        $statement->execute();
    }

    private function deleteRowsForAccountQuietly(PDO $cmsPdo, int $accountId): void
    {
        try {
            $this->deleteRowsForAccount($cmsPdo, $accountId);
        } catch (Throwable) {
            // A failed cleanup must not mask the real test result.
        }
    }

    private static function record(
        string $tokenHash,
        int $accountId,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $idleExpiresAt,
    ): SessionRecord {
        return new SessionRecord(
            tokenHash: $tokenHash,
            accountId: $accountId,
            authMethod: 'password',
            csrfTokenHash: null,
            createdAt: $createdAt,
            lastActivityAt: $createdAt,
            idleExpiresAt: $idleExpiresAt,
            absoluteExpiresAt: $createdAt->modify('+604800 seconds'),
            stepUpAt: null,
        );
    }

    private static function nowUtcTruncatedToSeconds(): DateTimeImmutable
    {
        $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        return new DateTimeImmutable($now, new DateTimeZone('UTC'));
    }
}
