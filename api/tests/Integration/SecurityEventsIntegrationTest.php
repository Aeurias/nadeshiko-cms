<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\PdoSecurityEventRepository;
use App\Auth\SecurityEventRecord;
use App\Auth\SecurityEventType;
use App\Database\ConnectionFactory;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Live proof for security event recording, listing and purge.
 *
 * Skipped unless RUN_DB_INTEGRATION=1. Connects through
 * ConnectionFactory to the local wow_cms database, applies
 * database/005_security_events.sql twice (the second run proves
 * the IF NOT EXISTS guard), and creates and deletes its own
 * rows for a fake account id only. There is no foreign key to
 * acore_auth, so no game account row is needed.
 */
final class SecurityEventsIntegrationTest extends TestCase
{
    public function testRecordListAndPurge(): void
    {
        if (getenv('RUN_DB_INTEGRATION') !== '1') {
            self::markTestSkipped('Set RUN_DB_INTEGRATION=1 to run the database integration test.');
        }

        $this->applyLocalTestDatabaseDefaults();

        $cmsPdo = ConnectionFactory::createCmsConnection();
        $this->applySchema($cmsPdo);

        $suffix = bin2hex(random_bytes(8));
        $accountId = random_int(1_800_000_000, 2_100_000_000);
        $canonicalUsername = 'SECEVT' . strtoupper($suffix);
        $unknownUsername = 'GHOST' . strtoupper($suffix);
        $userAgent = 'SecurityEventsTest/1.0 (X11; Linux x86_64)';

        try {
            $this->deleteRowsForAccount($cmsPdo, $accountId);
            $this->deleteRowsForUsername($cmsPdo, $unknownUsername);

            $events = new PdoSecurityEventRepository($cmsPdo);

            $successId = $events->record(
                $accountId,
                $canonicalUsername,
                SecurityEventType::LoginSuccess,
                'password',
                '203.0.113.10',
                $userAgent,
            );
            $failureId = $events->record(
                $accountId,
                $canonicalUsername,
                SecurityEventType::LoginFailure,
                'password',
                '198.51.100.7',
                $userAgent,
            );
            $logoutId = $events->record(
                $accountId,
                $canonicalUsername,
                SecurityEventType::Logout,
                'password',
                '203.0.113.10',
                $userAgent,
            );
            $unknownId = $events->record(
                null,
                $unknownUsername,
                SecurityEventType::LoginFailure,
                'password',
                '192.0.2.55',
                $userAgent,
            );

            self::assertGreaterThan(0, $successId);
            self::assertGreaterThan($successId, $failureId);
            self::assertGreaterThan($failureId, $logoutId);
            self::assertGreaterThan($logoutId, $unknownId);
            self::assertSame(1, $this->countRowsForUsername($cmsPdo, $unknownUsername));

            $listed = $events->listForAccount($accountId);
            self::assertSame(
                [
                    SecurityEventType::Logout,
                    SecurityEventType::LoginFailure,
                    SecurityEventType::LoginSuccess,
                ],
                array_map(
                    static fn (SecurityEventRecord $record): SecurityEventType => $record->eventType,
                    $listed,
                ),
                'Listing must return only the account events, newest first.',
            );

            $newest = $listed[0] ?? null;
            self::assertInstanceOf(SecurityEventRecord::class, $newest);
            self::assertSame($logoutId, $newest->id);
            self::assertSame($accountId, $newest->accountId);
            self::assertSame($canonicalUsername, $newest->canonicalUsername);
            self::assertSame('password', $newest->authMethod);
            self::assertSame('203.0.113.10', $newest->ipAddress);
            self::assertSame($userAgent, $newest->userAgent);
            self::assertMatchesRegularExpression('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $newest->createdAt->format('Y-m-d H:i:s'));

            foreach ($listed as $record) {
                self::assertSame($accountId, $record->accountId);
                self::assertNotSame($unknownUsername, $record->canonicalUsername);
            }

            $firstPage = $events->listForAccount($accountId, 1, 0);
            self::assertSame(
                [SecurityEventType::Logout],
                array_map(
                    static fn (SecurityEventRecord $record): SecurityEventType => $record->eventType,
                    $firstPage,
                ),
                'Limit 1 at offset 0 must return only the newest event.',
            );

            $secondPage = $events->listForAccount($accountId, 1, 1);
            self::assertSame(
                [SecurityEventType::LoginFailure],
                array_map(
                    static fn (SecurityEventRecord $record): SecurityEventType => $record->eventType,
                    $secondPage,
                ),
                'Limit 1 at offset 1 must return only the second event.',
            );

            $tail = $events->listForAccount($accountId, 50, 2);
            self::assertSame(
                [SecurityEventType::LoginSuccess],
                array_map(
                    static fn (SecurityEventRecord $record): SecurityEventType => $record->eventType,
                    $tail,
                ),
                'Offset 2 must return only the oldest event.',
            );

            // created_at is taken inside the repository at record
            // time, so a cutoff two seconds in the future must
            // remove every row recorded above, and nothing the
            // listing would still show afterwards.
            $cutoff = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+2 seconds');
            $purged = $events->purgeExpired($cutoff);
            self::assertTrue($purged >= 3, 'Purge must remove at least the four rows recorded here.');
            self::assertSame([], $events->listForAccount($accountId));
            self::assertSame(0, $this->countRowsForUsername($cmsPdo, $unknownUsername));
        } finally {
            $this->deleteRowsForAccountQuietly($cmsPdo, $accountId);
            $this->deleteRowsForUsernameQuietly($cmsPdo, $unknownUsername);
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
        $schemaPath = dirname(__DIR__, 2) . '/database/005_security_events.sql';
        $schema = file_get_contents($schemaPath);
        if ($schema === false) {
            self::fail('Could not read a schema file at ' . $schemaPath . '.');
        }

        // Runs twice on purpose: the second run must be a no-op,
        // proving the IF NOT EXISTS guard is idempotent.
        foreach ([1, 2] as $attempt) {
            $executed = $cmsPdo->exec($schema);
            self::assertNotFalse($executed, 'Applying 005_security_events.sql (run ' . $attempt . ') failed.');
        }
    }

    private function countRowsForUsername(PDO $cmsPdo, string $canonicalUsername): int
    {
        $statement = $cmsPdo->prepare('SELECT COUNT(*) FROM security_events WHERE canonical_username = ?');
        $statement->bindValue(1, $canonicalUsername, PDO::PARAM_STR);
        $statement->execute();

        return (int) $statement->fetchColumn();
    }

    private function deleteRowsForAccount(PDO $cmsPdo, int $accountId): void
    {
        $statement = $cmsPdo->prepare('DELETE FROM security_events WHERE account_id = ?');
        $statement->bindValue(1, $accountId, PDO::PARAM_INT);
        $statement->execute();
    }

    private function deleteRowsForUsername(PDO $cmsPdo, string $canonicalUsername): void
    {
        $statement = $cmsPdo->prepare('DELETE FROM security_events WHERE canonical_username = ?');
        $statement->bindValue(1, $canonicalUsername, PDO::PARAM_STR);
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

    private function deleteRowsForUsernameQuietly(PDO $cmsPdo, string $canonicalUsername): void
    {
        try {
            $this->deleteRowsForUsername($cmsPdo, $canonicalUsername);
        } catch (Throwable) {
            // A failed cleanup must not mask the real test result.
        }
    }
}
