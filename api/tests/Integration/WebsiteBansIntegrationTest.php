<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\PdoWebsiteBanRepository;
use App\Auth\WebsiteBanRecord;
use App\Database\ConnectionFactory;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Live proof for the website_bans repository in wow_cms.
 *
 * Skipped unless RUN_DB_INTEGRATION=1. Connects through
 * ConnectionFactory to the local wow_cms database, applies
 * database/016_website_bans.sql twice (the second run proves
 * the IF NOT EXISTS guard), then bans, re-bans, lists and
 * unbans its own two fake account ids only. The ids sit in a
 * high range and no acore_auth row is touched.
 */
final class WebsiteBansIntegrationTest extends TestCase
{
    private const ACCOUNT_ID_A = 2_147_483_011;

    private const ACCOUNT_ID_B = 2_147_483_012;

    private const OPERATOR_ID = 2_147_483_013;

    private ?PDO $cmsPdo = null;

    public function testWebsiteBanLifecycleAndExpirySemantics(): void
    {
        if (getenv('RUN_DB_INTEGRATION') !== '1') {
            self::markTestSkipped('Set RUN_DB_INTEGRATION=1 to run the database integration test.');
        }

        $this->applyLocalTestDatabaseDefaults();

        $this->cmsPdo = ConnectionFactory::createCmsConnection();
        $this->applyWebsiteBansSchema($this->cmsPdo);

        $repository = new PdoWebsiteBanRepository($this->cmsPdo);
        $now = self::nowUtcTruncatedToSeconds();
        $later = $now->modify('+3600 seconds');
        $pastExpiry = $now->modify('-60 seconds');
        $futureExpiry = $now->modify('+86400 seconds');

        try {
            $this->cleanupRows();

            self::assertFalse($repository->isBanned(self::ACCOUNT_ID_A, $now));
            self::assertFalse($repository->isBanned(self::ACCOUNT_ID_B, $now));
            self::assertNull($repository->find(self::ACCOUNT_ID_A));

            $repository->ban(self::ACCOUNT_ID_A, 'spam behaviour', self::OPERATOR_ID, $now, null);

            self::assertTrue($repository->isBanned(self::ACCOUNT_ID_A, $now));
            $stored = $repository->find(self::ACCOUNT_ID_A);
            self::assertNotNull($stored);
            self::assertSame('spam behaviour', $stored->reason);
            self::assertSame(self::OPERATOR_ID, $stored->bannedBy);
            self::assertSame($now->format('Y-m-d H:i:s'), $stored->bannedAt->format('Y-m-d H:i:s'));
            self::assertNull($stored->expiresAt);

            // An already-expired ban row is stored but inactive.
            $repository->ban(self::ACCOUNT_ID_B, null, self::OPERATOR_ID, $now, $pastExpiry);

            self::assertFalse($repository->isBanned(self::ACCOUNT_ID_B, $now));
            $expired = $repository->find(self::ACCOUNT_ID_B);
            self::assertNotNull($expired);
            self::assertNull($expired->reason);
            self::assertNotNull($expired->expiresAt);
            self::assertSame($pastExpiry->format('Y-m-d H:i:s'), $expired->expiresAt->format('Y-m-d H:i:s'));

            // listActive returns the permanent ban only, not the
            // expired one.
            $activeIds = array_map(
                static fn (WebsiteBanRecord $record): int => $record->accountId,
                $repository->listActive($now),
            );
            self::assertContains(self::ACCOUNT_ID_A, $activeIds);
            self::assertNotContains(self::ACCOUNT_ID_B, $activeIds);

            // Re-banning replaces the stored row in place.
            $repository->ban(self::ACCOUNT_ID_A, 'repeat spam', self::OPERATOR_ID, $later, $futureExpiry);

            $replaced = $repository->find(self::ACCOUNT_ID_A);
            self::assertNotNull($replaced);
            self::assertSame('repeat spam', $replaced->reason);
            self::assertSame($later->format('Y-m-d H:i:s'), $replaced->bannedAt->format('Y-m-d H:i:s'));
            self::assertNotNull($replaced->expiresAt);
            self::assertSame($futureExpiry->format('Y-m-d H:i:s'), $replaced->expiresAt->format('Y-m-d H:i:s'));

            // The replacement ban is active before its expiry and
            // inactive once the expiry has passed.
            self::assertTrue($repository->isBanned(self::ACCOUNT_ID_A, $now));
            self::assertFalse($repository->isBanned(self::ACCOUNT_ID_A, $futureExpiry->modify('+1 second')));
            self::assertFalse($repository->isBanned(self::ACCOUNT_ID_A, $futureExpiry));

            $repository->unban(self::ACCOUNT_ID_A);

            self::assertFalse($repository->isBanned(self::ACCOUNT_ID_A, $now));
            self::assertNull($repository->find(self::ACCOUNT_ID_A));

            $repository->unban(self::ACCOUNT_ID_A);
            self::assertFalse($repository->isBanned(self::ACCOUNT_ID_A, $now));
        } finally {
            $this->cleanupRows();
        }
    }

    /**
     * Fill unset DB_CMS_* variables with the local test stack values,
     * mirroring AdminAccountsIntegrationTest. Host and credentials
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

    private function applyWebsiteBansSchema(PDO $cmsPdo): void
    {
        $schemaPath = dirname(__DIR__, 2) . '/database/016_website_bans.sql';
        $schema = file_get_contents($schemaPath);
        if ($schema === false) {
            self::fail('Could not read the website bans schema at ' . $schemaPath . '.');
        }

        // 016 runs twice on purpose: the second run must be a
        // no-op, proving its IF NOT EXISTS guard is idempotent.
        foreach ([1, 2] as $attempt) {
            $executed = $cmsPdo->exec($schema);
            self::assertNotFalse($executed, 'Applying database/016_website_bans.sql failed.');
        }
    }

    private function cleanupRows(): void
    {
        if ($this->cmsPdo === null) {
            return;
        }

        foreach ([self::ACCOUNT_ID_A, self::ACCOUNT_ID_B] as $accountId) {
            try {
                $statement = $this->cmsPdo->prepare(
                    'DELETE FROM website_bans WHERE account_id = ?',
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
