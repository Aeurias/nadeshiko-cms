<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\OAuth\PdoOAuthIdentityRepository;
use App\Database\ConnectionFactory;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Live proof for linked OAuth identity storage.
 *
 * Skipped unless RUN_DB_INTEGRATION=1. Connects through
 * ConnectionFactory to the local wow_cms database, applies
 * database/009_oauth_identities.sql twice (the second run
 * proves the IF NOT EXISTS guard), and creates and deletes
 * its own rows for fake account ids only. There is no
 * foreign key to acore_auth, so no game account row is
 * needed.
 */
final class OAuthIdentitiesIntegrationTest extends TestCase
{
    public function testLinkUpsertTouchAndDelete(): void
    {
        if (getenv('RUN_DB_INTEGRATION') !== '1') {
            self::markTestSkipped('Set RUN_DB_INTEGRATION=1 to run the database integration test.');
        }

        $this->applyLocalTestDatabaseDefaults();

        $cmsPdo = ConnectionFactory::createCmsConnection();
        $this->applySchema($cmsPdo);

        $suffix = bin2hex(random_bytes(8));
        $providerUserId = 'sub-' . $suffix;
        $firstAccountId = random_int(1_800_000_000, 2_000_000_000);
        $secondAccountId = random_int(2_000_000_001, 2_100_000_000);

        $repository = new PdoOAuthIdentityRepository($cmsPdo);

        try {
            $this->deleteRowsForProviderUser($cmsPdo, $providerUserId);

            $linked = $repository->linkAccount('google', $providerUserId, $firstAccountId, 'First@Example.com');
            self::assertGreaterThan(0, $linked->id);
            self::assertSame('google', $linked->provider);
            self::assertSame($providerUserId, $linked->providerUserId);
            self::assertSame($firstAccountId, $linked->accountId);
            self::assertSame('first@example.com', $linked->email);
            self::assertNull($linked->lastLoginAt);

            $relinked = $repository->linkAccount('google', $providerUserId, $secondAccountId, null);
            self::assertSame($linked->id, $relinked->id, 'Re-linking must update the same row, not insert a second.');
            self::assertSame($firstAccountId, $relinked->accountId, 'Re-linking must never move an identity to a different account silently.');
            self::assertSame(
                'first@example.com',
                $relinked->email,
                'A null email on re-link must keep the captured address.',
            );
            self::assertSame(
                $linked->createdAt->format('Y-m-d H:i:s'),
                $relinked->createdAt->format('Y-m-d H:i:s'),
            );

            // The identity never moved, so it still belongs to the
            // first account. Only a link for that same account may
            // replace the captured email.
            $relinkedWithEmail = $repository->linkAccount(
                'google',
                $providerUserId,
                $firstAccountId,
                'second@example.com',
            );
            self::assertSame($linked->id, $relinkedWithEmail->id);
            self::assertSame($firstAccountId, $relinkedWithEmail->accountId);
            self::assertSame('second@example.com', $relinkedWithEmail->email);

            $found = $repository->findByProvider('google', $providerUserId);
            self::assertNotNull($found);
            self::assertSame($relinkedWithEmail->id, $found->id);

            $repository->touchLogin(
                'google',
                $providerUserId,
                new DateTimeImmutable('2026-01-02 03:04:05', new DateTimeZone('UTC')),
            );
            $touched = $repository->findByProvider('google', $providerUserId);
            self::assertNotNull($touched);
            $lastLoginAt = $touched->lastLoginAt;
            self::assertNotNull($lastLoginAt);
            self::assertSame('2026-01-02 03:04:05', $lastLoginAt->format('Y-m-d H:i:s'));
            self::assertSame('UTC', $lastLoginAt->getTimezone()->getName());

            $repository->linkAccount('discord', $providerUserId, $secondAccountId, 'second@example.com');
            $repository->deleteForAccount('google', $firstAccountId);
            self::assertNull($repository->findByProvider('google', $providerUserId));
            self::assertNotNull(
                $repository->findByProvider('discord', $providerUserId),
                'Deleting one provider must leave other providers for the account untouched.',
            );

            $repository->deleteForAccount('discord', $secondAccountId);
            self::assertNull($repository->findByProvider('discord', $providerUserId));
        } finally {
            $this->deleteRowsForProviderUserQuietly($cmsPdo, $providerUserId);
        }
    }

    /**
     * Fill unset DB_CMS_* variables with the local test stack
     * values, and pin the database name to wow_cms. Mirrors
     * SecurityEventsIntegrationTest: the app container default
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
        $schemaPath = dirname(__DIR__, 2) . '/database/009_oauth_identities.sql';
        $schema = file_get_contents($schemaPath);
        if ($schema === false) {
            self::fail('Could not read a schema file at ' . $schemaPath . '.');
        }

        // Runs twice on purpose: the second run must be a no-op,
        // proving the IF NOT EXISTS guard is idempotent.
        foreach ([1, 2] as $attempt) {
            $executed = $cmsPdo->exec($schema);
            self::assertNotFalse($executed, 'Applying 009_oauth_identities.sql (run ' . $attempt . ') failed.');
        }
    }

    private function deleteRowsForProviderUser(PDO $cmsPdo, string $providerUserId): void
    {
        $statement = $cmsPdo->prepare('DELETE FROM oauth_identities WHERE provider_user_id = ?');
        $statement->bindValue(1, $providerUserId, PDO::PARAM_STR);
        $statement->execute();
    }

    private function deleteRowsForProviderUserQuietly(PDO $cmsPdo, string $providerUserId): void
    {
        try {
            $this->deleteRowsForProviderUser($cmsPdo, $providerUserId);
        } catch (Throwable) {
            // A failed cleanup must not mask the real test result.
        }
    }
}
