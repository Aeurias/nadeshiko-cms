<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\PdoTokenRepository;
use App\Auth\TokenPurpose;
use App\Database\ConnectionFactory;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Live proof for the token consume expiry predicate.
 *
 * Skipped unless RUN_DB_INTEGRATION=1. Connects through
 * ConnectionFactory to the local wow_cms database, applies
 * database/001_identities.sql, then creates and deletes its
 * own token_records rows only.
 */
final class PdoTokenRepositoryIntegrationTest extends TestCase
{
    private string $username = '';

    private ?PDO $cmsPdo = null;

    public function testConsumeRejectsExpiredUnconsumedToken(): void
    {
        if (getenv('RUN_DB_INTEGRATION') !== '1') {
            self::markTestSkipped('Set RUN_DB_INTEGRATION=1 to run the database integration test.');
        }

        $this->applyLocalTestDatabaseDefaults();

        $this->cmsPdo = ConnectionFactory::createCmsConnection();
        $this->applyIdentitiesSchema($this->cmsPdo);

        $this->username = 'TKIT' . strtoupper(bin2hex(random_bytes(4)));

        try {
            $tokens = new PdoTokenRepository($this->cmsPdo);
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

            $expiredHash = hash('sha256', 'expired-token-' . $this->username);
            $expiredId = $tokens->save(
                $this->username,
                TokenPurpose::PasswordReset,
                $expiredHash,
                $now->modify('-60 seconds'),
            );
            self::assertFalse(
                $tokens->consume($expiredId),
                'An expired unconsumed token must not be consumed.',
            );

            $liveHash = hash('sha256', 'live-token-' . $this->username);
            $liveId = $tokens->save(
                $this->username,
                TokenPurpose::PasswordReset,
                $liveHash,
                $now->modify('+1800 seconds'),
            );
            self::assertTrue($tokens->consume($liveId));
            self::assertFalse($tokens->consume($liveId));
        } finally {
            $this->cleanup();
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

    private function applyIdentitiesSchema(PDO $cmsPdo): void
    {
        $schemaPath = dirname(__DIR__, 2) . '/database/001_identities.sql';
        $schema = file_get_contents($schemaPath);
        if ($schema === false) {
            self::fail('Could not read the identities schema at ' . $schemaPath . '.');
        }

        $executed = $cmsPdo->exec($schema);
        self::assertNotFalse($executed, 'Applying database/001_identities.sql failed.');
    }

    private function cleanup(): void
    {
        if ($this->cmsPdo === null || $this->username === '') {
            return;
        }

        try {
            $statement = $this->cmsPdo->prepare('DELETE FROM token_records WHERE username = ?');
            $statement->bindValue(1, $this->username, PDO::PARAM_STR);
            $statement->execute();
        } catch (Throwable) {
            // A failed cleanup must not mask the real test result.
        }
    }
}
