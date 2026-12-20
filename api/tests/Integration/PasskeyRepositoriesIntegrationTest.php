<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Passkey\PdoPasskeyChallengeRepository;
use App\Auth\Passkey\PdoPasskeyCredentialRepository;
use App\Database\ConnectionFactory;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Live proof for the passkey repositories against MariaDB.
 *
 * Skipped unless RUN_DB_INTEGRATION=1. Connects through
 * ConnectionFactory to the local wow_cms database, applies
 * database/013_passkey_credentials.sql and
 * database/014_passkey_challenges.sql, then exercises
 * credential CRUD and challenge consume/expiry/cleanup with
 * its own random account ids and deletes every row it made.
 */
final class PasskeyRepositoriesIntegrationTest extends TestCase
{
    private ?PDO $cmsPdo = null;

    /**
     * @var list<int>
     */
    private array $accountIds = [];

    /**
     * @var list<string>
     */
    private array $challengeBytes = [];

    public function testCredentialCrudAndChallengeLifecycle(): void
    {
        if (getenv('RUN_DB_INTEGRATION') !== '1') {
            self::markTestSkipped('Set RUN_DB_INTEGRATION=1 to run the database integration test.');
        }

        $this->applyLocalTestDatabaseDefaults();
        $this->cmsPdo = ConnectionFactory::createCmsConnection();
        $this->applySchema($this->cmsPdo);

        $accountId = random_int(1_000_000_000, 2_000_000_000);
        $otherAccountId = random_int(1_000_000_000, 2_000_000_000);
        $this->accountIds = [$accountId, $otherAccountId];

        try {
            $credentials = new PdoPasskeyCredentialRepository($this->cmsPdo);
            $challenges = new PdoPasskeyChallengeRepository($this->cmsPdo);
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

            $credentialId = "\x00\xff" . random_bytes(30);
            $publicKeyCose = random_bytes(77);
            $rowId = $credentials->create(
                $accountId,
                $credentialId,
                $publicKeyCose,
                0,
                ['internal', 'hybrid'],
                null,
                $now,
            );

            $stored = $credentials->findByCredentialId($credentialId);
            self::assertNotNull($stored);
            self::assertSame($rowId, $stored->id);
            self::assertSame($accountId, $stored->accountId);
            self::assertSame($credentialId, $stored->credentialId);
            self::assertSame($publicKeyCose, $stored->publicKeyCose);
            self::assertSame(['internal', 'hybrid'], $stored->transports);

            $listed = $credentials->listForAccount($accountId);
            self::assertCount(1, $listed);

            self::assertFalse($credentials->rename($rowId, $otherAccountId, 'Stolen'));
            self::assertTrue($credentials->rename($rowId, $accountId, 'Phone'));

            $credentials->touchSignCount($credentialId, 4, $now->modify('+60 seconds'));
            $touched = $credentials->findByCredentialId($credentialId);
            self::assertNotNull($touched);
            self::assertSame(4, $touched->signCount);
            self::assertSame('Phone', $touched->name);
            self::assertNotNull($touched->lastUsedAt);

            $liveChallenge = random_bytes(32);
            $this->challengeBytes[] = $liveChallenge;
            $challenges->save($accountId, 'registration', $liveChallenge, $now->modify('+300 seconds'));
            $consumed = $challenges->consume($liveChallenge, 'registration', $now);
            self::assertNotNull($consumed);
            self::assertSame($accountId, $consumed->accountId);
            self::assertNull(
                $challenges->consume($liveChallenge, 'registration', $now),
                'A consumed challenge must not be usable twice.',
            );

            $expiredChallenge = random_bytes(32);
            $this->challengeBytes[] = $expiredChallenge;
            $challenges->save(null, 'authentication', $expiredChallenge, $now->modify('-60 seconds'));
            self::assertNull($challenges->consume($expiredChallenge, 'authentication', $now));

            $sweepChallenge = random_bytes(32);
            $this->challengeBytes[] = $sweepChallenge;
            $challenges->save(null, 'authentication', $sweepChallenge, $now->modify('-60 seconds'));
            self::assertGreaterThanOrEqual(1, $challenges->deleteExpired($now));

            self::assertFalse($credentials->delete($rowId, $otherAccountId));
            self::assertTrue($credentials->delete($rowId, $accountId));
            self::assertNull($credentials->findByCredentialId($credentialId));
        } finally {
            $this->cleanup();
        }
    }

    /**
     * Fill unset DB_CMS_* variables with the local test stack values,
     * mirroring PdoTokenRepositoryIntegrationTest. Host and credentials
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

    private function applySchema(PDO $cmsPdo): void
    {
        foreach (['013_passkey_credentials.sql', '014_passkey_challenges.sql'] as $file) {
            $schemaPath = dirname(__DIR__, 2) . '/database/' . $file;
            $schema = file_get_contents($schemaPath);
            if ($schema === false) {
                self::fail('Could not read the passkey schema at ' . $schemaPath . '.');
            }

            $executed = $cmsPdo->exec($schema);
            self::assertNotFalse($executed, 'Applying ' . $file . ' failed.');
        }
    }

    private function cleanup(): void
    {
        if ($this->cmsPdo === null) {
            return;
        }

        try {
            foreach ($this->accountIds as $accountId) {
                $statement = $this->cmsPdo->prepare('DELETE FROM passkey_credentials WHERE account_id = ?');
                $statement->bindValue(1, $accountId, PDO::PARAM_INT);
                $statement->execute();

                $statement = $this->cmsPdo->prepare('DELETE FROM passkey_challenges WHERE account_id = ?');
                $statement->bindValue(1, $accountId, PDO::PARAM_INT);
                $statement->execute();
            }

            foreach ($this->challengeBytes as $challenge) {
                $statement = $this->cmsPdo->prepare('DELETE FROM passkey_challenges WHERE challenge = ?');
                $statement->bindValue(1, $challenge, PDO::PARAM_LOB);
                $statement->execute();
            }
        } catch (Throwable) {
            // A failed cleanup must not mask the real test result.
        }
    }
}
