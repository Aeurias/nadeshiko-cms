<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\PdoAdminAccountRepository;
use App\Database\ConnectionFactory;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Live proof for the admin_accounts repository in wow_cms.
 *
 * Skipped unless RUN_DB_INTEGRATION=1. Connects through
 * ConnectionFactory to the local wow_cms database, applies
 * database/012_admin_accounts.sql twice (the second run proves
 * the IF NOT EXISTS guard), then grants, re-grants, lists and
 * revokes its own two fake account ids only. The ids sit in a
 * high range and no acore_auth row is touched.
 */
final class AdminAccountsIntegrationTest extends TestCase
{
    private const ACCOUNT_ID_A = 2_147_483_001;

    private const ACCOUNT_ID_B = 2_147_483_002;

    private ?PDO $cmsPdo = null;

    public function testAdminGrantLifecycle(): void
    {
        if (getenv('RUN_DB_INTEGRATION') !== '1') {
            self::markTestSkipped('Set RUN_DB_INTEGRATION=1 to run the database integration test.');
        }

        $this->applyLocalTestDatabaseDefaults();

        $this->cmsPdo = ConnectionFactory::createCmsConnection();
        $this->applyAdminAccountsSchema($this->cmsPdo);

        $repository = new PdoAdminAccountRepository($this->cmsPdo);
        $grantedAt = self::nowUtcTruncatedToSeconds();
        $regrantedAt = $grantedAt->modify('+3600 seconds');

        try {
            $this->cleanupRows();

            self::assertFalse($repository->isAdmin(self::ACCOUNT_ID_A));
            self::assertFalse($repository->isAdmin(self::ACCOUNT_ID_B));
            self::assertNotContains(self::ACCOUNT_ID_A, $repository->listAdminIds());

            $repository->grant(self::ACCOUNT_ID_A, 'integration-operator', $grantedAt);

            self::assertTrue($repository->isAdmin(self::ACCOUNT_ID_A));
            self::assertContains(self::ACCOUNT_ID_A, $repository->listAdminIds());
            self::assertSame(
                [
                    'granted_by' => 'integration-operator',
                    'granted_at' => $grantedAt->format('Y-m-d H:i:s'),
                ],
                $this->storedGrant(self::ACCOUNT_ID_A),
            );

            // A repeat grant with a later time and a different
            // operator must preserve the original stored grant.
            $repository->grant(self::ACCOUNT_ID_A, 'other-operator', $regrantedAt);

            self::assertTrue($repository->isAdmin(self::ACCOUNT_ID_A));
            self::assertSame(
                [
                    'granted_by' => 'integration-operator',
                    'granted_at' => $grantedAt->format('Y-m-d H:i:s'),
                ],
                $this->storedGrant(self::ACCOUNT_ID_A),
            );

            $repository->grant(self::ACCOUNT_ID_B, null, $regrantedAt);

            self::assertTrue($repository->isAdmin(self::ACCOUNT_ID_B));
            self::assertSame(
                [
                    'granted_by' => null,
                    'granted_at' => $regrantedAt->format('Y-m-d H:i:s'),
                ],
                $this->storedGrant(self::ACCOUNT_ID_B),
            );

            $adminIds = $repository->listAdminIds();
            self::assertContains(self::ACCOUNT_ID_A, $adminIds);
            self::assertContains(self::ACCOUNT_ID_B, $adminIds);
            self::assertLessThan(
                array_search(self::ACCOUNT_ID_B, $adminIds, true),
                array_search(self::ACCOUNT_ID_A, $adminIds, true),
                'listAdminIds must be ordered by account id.',
            );

            $repository->revoke(self::ACCOUNT_ID_A);

            self::assertFalse($repository->isAdmin(self::ACCOUNT_ID_A));
            self::assertNotContains(self::ACCOUNT_ID_A, $repository->listAdminIds());
            self::assertTrue($repository->isAdmin(self::ACCOUNT_ID_B));

            $repository->revoke(self::ACCOUNT_ID_A);
            self::assertFalse($repository->isAdmin(self::ACCOUNT_ID_A));
        } finally {
            $this->cleanupRows();
        }
    }

    /**
     * Fill unset DB_CMS_* variables with the local test stack values,
     * mirroring SiteSettingsIntegrationTest. Host and credentials
     * only fill variables that are unset or empty, so explicit CI
     * values still win. The database name is pinned to wow_cms.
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

    private function applyAdminAccountsSchema(PDO $cmsPdo): void
    {
        $schemaPath = dirname(__DIR__, 2) . '/database/012_admin_accounts.sql';
        $schema = file_get_contents($schemaPath);
        if ($schema === false) {
            self::fail('Could not read the admin accounts schema at ' . $schemaPath . '.');
        }

        // 012 runs twice on purpose: the second run must be a
        // no-op, proving its IF NOT EXISTS guard is idempotent.
        foreach ([1, 2] as $attempt) {
            $executed = $cmsPdo->exec($schema);
            self::assertNotFalse($executed, 'Applying database/012_admin_accounts.sql failed.');
        }
    }

    /**
     * Read the raw stored grant for one fake account id.
     *
     * @return array{granted_by: ?string, granted_at: string}|null
     */
    private function storedGrant(int $accountId): ?array
    {
        if ($this->cmsPdo === null) {
            return null;
        }

        $statement = $this->cmsPdo->prepare(
            'SELECT granted_by, granted_at FROM admin_accounts WHERE account_id = ?',
        );
        $statement->bindValue(1, $accountId, PDO::PARAM_INT);
        $statement->execute();
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        $grantedBy = $row['granted_by'] ?? null;
        $grantedAt = $row['granted_at'] ?? null;

        return [
            'granted_by' => is_string($grantedBy) ? $grantedBy : null,
            'granted_at' => is_string($grantedAt) ? $grantedAt : '',
        ];
    }

    private function cleanupRows(): void
    {
        if ($this->cmsPdo === null) {
            return;
        }

        foreach ([self::ACCOUNT_ID_A, self::ACCOUNT_ID_B] as $accountId) {
            try {
                $statement = $this->cmsPdo->prepare(
                    'DELETE FROM admin_accounts WHERE account_id = ?',
                );
                $statement->bindValue(1, $accountId, PDO::PARAM_INT);
                $statement->execute();
            } catch (Throwable) {
                // A failed cleanup must not mask the real test result.
            }
        }
    }

    private static function nowUtcTruncatedToSeconds(): DateTimeImmutable
    {
        $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        return new DateTimeImmutable($now, new DateTimeZone('UTC'));
    }
}
