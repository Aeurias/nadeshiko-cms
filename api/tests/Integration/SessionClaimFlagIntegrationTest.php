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
 * Live proof for the claim_restricted session flag.
 *
 * Skipped unless RUN_DB_INTEGRATION=1. Connects through
 * ConnectionFactory to the local wow_cms database, applies
 * database/001_identities.sql, database/003_session_listing.sql
 * (the PDO repository also reads its ip_address and user_agent
 * columns), database/007_cms_claim_sessions.sql and
 * database/008_session_expiry_indexes.sql. The plain ALTER
 * migrations run only when the shared test database lacks their
 * objects; 008 checks information_schema itself, so it runs
 * twice and the second run proves the guard. The test creates
 * and deletes its own rows for a fake account id only. There is
 * no foreign key to acore_auth, so no game account row is
 * needed.
 *
 * Migration 007 must run before the PDO repository code that
 * reads claim_restricted is used, matching the 003 precedent.
 */
final class SessionClaimFlagIntegrationTest extends TestCase
{
    public function testClaimFlagRoundTripTouchClearAndSplitPurge(): void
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

        $restrictedHash = hash('sha256', 'session-claim-restricted-' . $suffix);
        $idleExpiredHash = hash('sha256', 'session-claim-idle-expired-' . $suffix);
        $absoluteExpiredHash = hash('sha256', 'session-claim-absolute-expired-' . $suffix);
        $bothExpiredHash = hash('sha256', 'session-claim-both-expired-' . $suffix);
        $csrfHash = hash('sha256', 'session-claim-csrf-' . $suffix);

        try {
            $this->deleteRowsForAccount($cmsPdo, $accountId);
            $sessions = new PdoSessionRepository($cmsPdo);

            // Sweep any pre-existing expired rows in the shared
            // test database, so the split-purge count below is
            // exact for the rows this test creates.
            $sessions->deleteExpired($now);

            $sessions->create(new SessionRecord(
                tokenHash: $restrictedHash,
                accountId: $accountId,
                authMethod: 'password',
                csrfTokenHash: $csrfHash,
                createdAt: $now,
                lastActivityAt: $now,
                idleExpiresAt: $now->modify('+14400 seconds'),
                absoluteExpiresAt: $now->modify('+604800 seconds'),
                claimRestricted: true,
            ));

            $readBack = $sessions->findByTokenHash($restrictedHash);
            self::assertNotNull($readBack);
            self::assertTrue($readBack->claimRestricted, 'A restricted session must read back restricted.');
            self::assertSame($csrfHash, $readBack->csrfTokenHash);

            $this->assertExpiryIndexesExist($cmsPdo);

            $touchNow = $now->modify('+600 seconds');
            $newIdle = $touchNow->modify('+7200 seconds');
            self::assertTrue(
                $sessions->touchSession($restrictedHash, $newIdle, $touchNow),
                'touchSession must slide a live session.',
            );
            self::assertFalse(
                $sessions->touchSession(
                    hash('sha256', 'session-claim-unknown-' . $suffix),
                    $newIdle,
                    $touchNow,
                ),
                'touchSession must not touch an unknown token hash.',
            );

            $touched = $sessions->findByTokenHash($restrictedHash);
            self::assertNotNull($touched);
            self::assertSame($newIdle->getTimestamp(), $touched->idleExpiresAt->getTimestamp());
            self::assertSame($touchNow->getTimestamp(), $touched->lastActivityAt->getTimestamp());
            self::assertTrue($touched->claimRestricted, 'Touch must preserve the claim flag.');
            self::assertSame($csrfHash, $touched->csrfTokenHash, 'Touch must preserve the CSRF hash.');

            $sessions->setClaimRestricted($restrictedHash, false);
            $cleared = $sessions->findByTokenHash($restrictedHash);
            self::assertNotNull($cleared);
            self::assertFalse($cleared->claimRestricted, 'setClaimRestricted(false) must persist.');
            self::assertSame(
                $newIdle->getTimestamp(),
                $cleared->idleExpiresAt->getTimestamp(),
                'Clearing the flag must not slide the idle expiry.',
            );
            self::assertSame(
                $touchNow->getTimestamp(),
                $cleared->lastActivityAt->getTimestamp(),
                'Clearing the flag must not count as activity.',
            );

            $sessions->create(self::expiredRecord(
                $idleExpiredHash,
                $accountId,
                $now->modify('-10 seconds'),
                $now->modify('+604800 seconds'),
            ));
            $sessions->create(self::expiredRecord(
                $absoluteExpiredHash,
                $accountId,
                $now->modify('+7200 seconds'),
                $now->modify('-10 seconds'),
            ));
            $sessions->create(self::expiredRecord(
                $bothExpiredHash,
                $accountId,
                $now->modify('-10 seconds'),
                $now->modify('-10 seconds'),
            ));

            self::assertFalse(
                $sessions->touchSession($idleExpiredHash, $newIdle, $now),
                'touchSession must not revive an idle-expired session.',
            );
            self::assertFalse(
                $sessions->touchSession($absoluteExpiredHash, $newIdle, $now),
                'touchSession must not revive an absolute-expired session.',
            );

            // One stopped row per expiry kind, plus the row that
            // is expired on both grounds counted once: the two
            // DELETE statements together remove exactly 3 rows.
            self::assertSame(3, $sessions->deleteExpired($now));
            self::assertNull($sessions->findByTokenHash($idleExpiredHash));
            self::assertNull($sessions->findByTokenHash($absoluteExpiredHash));
            self::assertNull($sessions->findByTokenHash($bothExpiredHash));
            self::assertNotNull(
                $sessions->findByTokenHash($restrictedHash),
                'The live session must survive the purge.',
            );
            self::assertSame(0, $sessions->deleteExpired($now));
        } finally {
            $this->deleteRowsForAccountQuietly($cmsPdo, $accountId);
        }
    }

    /**
     * Fill unset DB_CMS_* variables with the local test stack
     * values, and pin the database name to wow_cms. Mirrors
     * SessionListingIntegrationTest: the app container default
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

        // 003 and 007 are plain ALTER TABLE DDL, so they cannot
        // run twice. Apply each only when the shared test database
        // does not already carry its object.
        if (!$this->indexExists($cmsPdo, 'sessions', 'idx_account_created')) {
            $this->applyMigration($cmsPdo, '003_session_listing.sql');
        }
        if (!$this->columnExists($cmsPdo, 'sessions', 'claim_restricted')) {
            $this->applyMigration($cmsPdo, '007_cms_claim_sessions.sql');
        }

        // 008 checks information_schema itself, so it is safe to
        // apply twice; the second run proves the guard.
        $this->applyMigration($cmsPdo, '008_session_expiry_indexes.sql');
        $this->applyMigration($cmsPdo, '008_session_expiry_indexes.sql');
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

    private function columnExists(PDO $cmsPdo, string $table, string $column): bool
    {
        $statement = $cmsPdo->prepare(
            'SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        );
        $statement->bindValue(1, $table, PDO::PARAM_STR);
        $statement->bindValue(2, $column, PDO::PARAM_STR);
        $statement->execute();

        return (int) $statement->fetchColumn() > 0;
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

    private function assertExpiryIndexesExist(PDO $cmsPdo): void
    {
        $statement = $cmsPdo->prepare(
            "SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS"
            . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sessions'"
            . " AND INDEX_NAME IN ('idx_sessions_idle_expires_at', 'idx_sessions_absolute_expires_at')"
            . " GROUP BY INDEX_NAME",
        );
        $statement->execute();
        $names = $statement->fetchAll(PDO::FETCH_COLUMN);
        sort($names);
        self::assertSame(
            ['idx_sessions_absolute_expires_at', 'idx_sessions_idle_expires_at'],
            $names,
        );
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

    private static function expiredRecord(
        string $tokenHash,
        int $accountId,
        DateTimeImmutable $idleExpiresAt,
        DateTimeImmutable $absoluteExpiresAt,
    ): SessionRecord {
        $createdAt = $idleExpiresAt < $absoluteExpiresAt ? $idleExpiresAt : $absoluteExpiresAt;

        return new SessionRecord(
            tokenHash: $tokenHash,
            accountId: $accountId,
            authMethod: 'password',
            csrfTokenHash: null,
            createdAt: $createdAt->modify('-3600 seconds'),
            lastActivityAt: $createdAt->modify('-3600 seconds'),
            idleExpiresAt: $idleExpiresAt,
            absoluteExpiresAt: $absoluteExpiresAt,
            claimRestricted: true,
        );
    }

    private static function nowUtcTruncatedToSeconds(): DateTimeImmutable
    {
        $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        return new DateTimeImmutable($now, new DateTimeZone('UTC'));
    }
}
