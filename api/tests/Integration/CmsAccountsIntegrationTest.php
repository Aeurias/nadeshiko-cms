<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\CmsAccountSource;
use App\Auth\PdoCmsAccountRepository;
use App\Database\ConnectionFactory;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Live proof for the cms_accounts repository.
 *
 * Skipped unless RUN_DB_INTEGRATION=1. Connects through
 * ConnectionFactory to the local wow_cms database, applies
 * database/004_cms_accounts.sql idempotently, then creates and
 * deletes its own rows for two fake account ids only. The ids
 * sit in a high range and no acore_auth row is touched.
 */
final class CmsAccountsIntegrationTest extends TestCase
{
    private const ACCOUNT_ID_A = 2_147_483_001;

    private const ACCOUNT_ID_B = 2_147_483_002;

    private const EMAIL = 'cms-accounts-integration@example.test';

    private ?PDO $cmsPdo = null;

    public function testCmsAccountLifecycle(): void
    {
        if (getenv('RUN_DB_INTEGRATION') !== '1') {
            self::markTestSkipped('Set RUN_DB_INTEGRATION=1 to run the database integration test.');
        }

        $this->applyLocalTestDatabaseDefaults();

        $this->cmsPdo = ConnectionFactory::createCmsConnection();
        $this->applyCmsAccountsSchema($this->cmsPdo);

        $repository = new PdoCmsAccountRepository($this->cmsPdo);
        $now = self::nowUtcTruncatedToSeconds();
        $promotedAt = $now->modify('+60 seconds');
        $loginAt = $now->modify('+3660 seconds');

        try {
            $this->cleanupRows();

            self::assertNull($repository->findByAccountId(self::ACCOUNT_ID_A));

            $repository->touchLogin(self::ACCOUNT_ID_A, $now);
            self::assertNull(
                $repository->findByAccountId(self::ACCOUNT_ID_A),
                'touchLogin on an absent row must be a no-op.',
            );

            $firstA = $repository->ensureForAccount(self::ACCOUNT_ID_A, CmsAccountSource::Claim);
            self::assertSame(self::ACCOUNT_ID_A, $firstA->accountId);
            self::assertSame(CmsAccountSource::Claim, $firstA->source);
            self::assertNull($firstA->email);
            self::assertNull($firstA->pendingEmail);
            self::assertNull($firstA->emailVerifiedAt);
            self::assertNull($firstA->verifiedEmail);
            self::assertNull($firstA->claimedAt);
            self::assertNull($firstA->lastLoginAt);

            $secondA = $repository->ensureForAccount(
                self::ACCOUNT_ID_A,
                CmsAccountSource::Registration,
            );
            self::assertSame($firstA->id, $secondA->id);
            self::assertSame(
                CmsAccountSource::Claim,
                $secondA->source,
                'A repeat ensure must never overwrite the stored source.',
            );

            $firstB = $repository->ensureForAccount(self::ACCOUNT_ID_B, CmsAccountSource::Claim);
            self::assertNotSame($firstA->id, $firstB->id);

            $repository->savePendingEmail(self::ACCOUNT_ID_A, self::EMAIL);
            $repository->savePendingEmail(self::ACCOUNT_ID_B, self::EMAIL);

            $pendingA = $repository->findByAccountId(self::ACCOUNT_ID_A);
            self::assertNotNull($pendingA);
            self::assertSame(self::EMAIL, $pendingA->pendingEmail);
            self::assertNull($pendingA->email);
            self::assertNull($pendingA->verifiedEmail);

            $pendingB = $repository->findByAccountId(self::ACCOUNT_ID_B);
            self::assertNotNull($pendingB);
            self::assertSame(self::EMAIL, $pendingB->pendingEmail);

            self::assertNull(
                $repository->findByVerifiedEmail(self::EMAIL),
                'A pending email must not reserve the verified address.',
            );

            $repository->clearPendingEmail(self::ACCOUNT_ID_B);
            $clearedB = $repository->findByAccountId(self::ACCOUNT_ID_B);
            self::assertNotNull($clearedB);
            self::assertNull($clearedB->pendingEmail);
            $repository->savePendingEmail(self::ACCOUNT_ID_B, self::EMAIL);

            self::assertTrue(
                $repository->promoteVerifiedEmail(self::ACCOUNT_ID_A, self::EMAIL, $promotedAt),
            );

            $verifiedA = $repository->findByAccountId(self::ACCOUNT_ID_A);
            self::assertNotNull($verifiedA);
            self::assertSame(self::EMAIL, $verifiedA->email);
            self::assertNull($verifiedA->pendingEmail);
            self::assertSame(self::EMAIL, $verifiedA->verifiedEmail);
            self::assertNotNull($verifiedA->emailVerifiedAt);
            self::assertSame(
                $promotedAt->getTimestamp(),
                $verifiedA->emailVerifiedAt->getTimestamp(),
            );
            self::assertNotNull($verifiedA->claimedAt);
            self::assertSame($promotedAt->getTimestamp(), $verifiedA->claimedAt->getTimestamp());

            $byVerifiedEmail = $repository->findByVerifiedEmail(self::EMAIL);
            self::assertNotNull($byVerifiedEmail);
            self::assertSame($firstA->id, $byVerifiedEmail->id);
            self::assertSame(self::ACCOUNT_ID_A, $byVerifiedEmail->accountId);

            self::assertTrue(
                $repository->promoteVerifiedEmail(self::ACCOUNT_ID_B, self::EMAIL, $promotedAt),
                'A second account may verify the same address.',
            );

            $verifiedB = $repository->findByAccountId(self::ACCOUNT_ID_B);
            self::assertNotNull($verifiedB);
            self::assertSame(self::EMAIL, $verifiedB->email);
            self::assertNull($verifiedB->pendingEmail);
            self::assertSame(self::EMAIL, $verifiedB->verifiedEmail);
            self::assertNotNull($verifiedB->emailVerifiedAt);
            self::assertNotNull($verifiedB->claimedAt);

            $firstHolder = $repository->findByVerifiedEmail(self::EMAIL);
            self::assertNotNull($firstHolder);
            self::assertSame($firstA->id, $firstHolder->id);

            $repository->touchLogin(self::ACCOUNT_ID_A, $loginAt);
            $touchedA = $repository->findByAccountId(self::ACCOUNT_ID_A);
            self::assertNotNull($touchedA);
            self::assertNotNull($touchedA->lastLoginAt);
            self::assertSame($loginAt->getTimestamp(), $touchedA->lastLoginAt->getTimestamp());

            $repository->touchLogin(self::ACCOUNT_ID_B, $loginAt);
            $touchedB = $repository->findByAccountId(self::ACCOUNT_ID_B);
            self::assertNotNull($touchedB);
            self::assertNotNull($touchedB->lastLoginAt);
            self::assertSame($loginAt->getTimestamp(), $touchedB->lastLoginAt->getTimestamp());
        } finally {
            $this->cleanupRows();
        }
    }

    /**
     * Fill unset DB_CMS_* variables with the local test stack values,
     * mirroring PdoRepositoriesIntegrationTest. Host and credentials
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

    private function applyCmsAccountsSchema(PDO $cmsPdo): void
    {
        $schemaPath = dirname(__DIR__, 2) . '/database/004_cms_accounts.sql';
        if (!is_file($schemaPath)) {
            self::fail('Could not find the CMS accounts schema at ' . $schemaPath . '.');
        }

        $schema = file_get_contents($schemaPath);
        if ($schema === false) {
            self::fail('Could not read the CMS accounts schema at ' . $schemaPath . '.');
        }

        $executed = $cmsPdo->exec($schema);
        self::assertNotFalse($executed, 'Applying database/004_cms_accounts.sql failed.');

        $migrationPath = dirname(__DIR__, 2) . '/database/021_cms_accounts_shared_email.sql';
        $migration = file_get_contents($migrationPath);
        if ($migration === false) {
            self::fail('Could not read the migration at ' . $migrationPath . '.');
        }

        self::assertNotFalse(
            $cmsPdo->exec($migration),
            'Applying database/021_cms_accounts_shared_email.sql failed.',
        );
        self::assertNotFalse(
            $cmsPdo->exec($migration),
            'Re-running database/021_cms_accounts_shared_email.sql failed.',
        );
    }

    private function cleanupRows(): void
    {
        if ($this->cmsPdo === null) {
            return;
        }

        foreach ([self::ACCOUNT_ID_A, self::ACCOUNT_ID_B] as $accountId) {
            try {
                $statement = $this->cmsPdo->prepare(
                    'DELETE FROM cms_accounts WHERE account_id = ?',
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
