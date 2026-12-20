<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\PdoAccountRepository;
use App\Auth\PdoTokenRepository;
use App\Auth\Srp6Verifier;
use App\Auth\TokenPurpose;
use App\Database\ConnectionFactory;
use App\Session\PdoSessionRepository;
use App\Session\SessionRecord;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Live round-trip proof for the PDO repositories.
 *
 * Skipped unless RUN_DB_INTEGRATION=1. Connects through
 * ConnectionFactory to the local test databases (wow_cms and
 * acore_auth_test), applies database/001_identities.sql, then
 * creates and deletes its own rows only.
 */
final class PdoRepositoriesIntegrationTest extends TestCase
{
    private string $username = '';

    private ?PDO $cmsPdo = null;

    private ?PDO $acorePdo = null;

    private ?int $accountId = null;

    public function testAccountSessionAndTokenRepositoriesRoundTrip(): void
    {
        if (getenv('RUN_DB_INTEGRATION') !== '1') {
            self::markTestSkipped('Set RUN_DB_INTEGRATION=1 to run the database integration test.');
        }

        $this->applyLocalTestDatabaseDefaults();

        $this->cmsPdo = ConnectionFactory::createCmsConnection();
        $this->acorePdo = ConnectionFactory::createAcoreAuthConnection();
        $this->applyIdentitiesSchema($this->cmsPdo);

        $this->username = 'PDOIT' . strtoupper(bin2hex(random_bytes(4)));

        try {
            $this->accountId = $this->runAccountCycle($this->acorePdo);
            $this->runSessionCycle($this->cmsPdo, $this->accountId);
            $this->runTokenCycle($this->cmsPdo);
        } finally {
            $this->cleanup();
        }
    }

    /**
     * Fill unset DB_* variables with the local test stack values.
     *
     * The app container sets production-like database names
     * (nadeshiko_cms, acore_auth) that do not exist in the local
     * MariaDB container, so this test pins the local test database
     * names by design. Host and credentials only fill variables
     * that are unset or empty, so explicit CI values still win.
     * The password is the placeholder from
     * docker/db/init/01-create-test-databases.sql.
     */
    private function applyLocalTestDatabaseDefaults(): void
    {
        $defaults = [
            'DB_CMS_HOST' => 'db',
            'DB_CMS_PORT' => '3306',
            'DB_CMS_USER' => 'wow_cms_dev',
            'DB_CMS_PASS' => 'dev-only-change-me',
            'DB_ACORE_AUTH_HOST' => 'db',
            'DB_ACORE_AUTH_PORT' => '3306',
            'DB_ACORE_AUTH_USER' => 'wow_cms_dev',
            'DB_ACORE_AUTH_PASS' => 'dev-only-change-me',
        ];

        foreach ($defaults as $name => $value) {
            $current = getenv($name);
            if ($current === false || $current === '') {
                putenv($name . '=' . $value);
                $_ENV[$name] = $value;
                $_SERVER[$name] = $value;
            }
        }

        $testDatabaseNames = [
            'DB_CMS_NAME' => 'wow_cms',
            'DB_ACORE_AUTH_NAME' => 'acore_auth_test',
        ];

        foreach ($testDatabaseNames as $name => $value) {
            putenv($name . '=' . $value);
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }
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

    private function runAccountCycle(PDO $acorePdo): int
    {
        $accounts = new PdoAccountRepository($acorePdo);

        self::assertNull($accounts->findByUsername($this->username));

        $salt = str_repeat("\x00\xff\x41\x80", 8);
        $verifier = Srp6Verifier::createVerifier($this->username, 'Pass1234', $salt);

        $accountId = $accounts->createAccount($this->username, $salt, $verifier);
        self::assertGreaterThan(0, $accountId);

        $created = $accounts->findByUsername($this->username);
        self::assertNotNull($created);
        self::assertSame($accountId, $created->id);
        self::assertSame($this->username, $created->username);
        self::assertSame($salt, $created->salt, 'Salt must round-trip byte-exactly.');
        self::assertSame($verifier, $created->verifier, 'Verifier must round-trip byte-exactly.');
        self::assertTrue(
            Srp6Verifier::verify($this->username, 'Pass1234', $created->salt, $created->verifier),
            'Stored salt and verifier must verify the original password.',
        );

        $rotatedSalt = str_repeat("\xff\x00\x80\x7f", 8);
        $rotatedVerifier = Srp6Verifier::createVerifier($this->username, 'NewPass99', $rotatedSalt);
        $accounts->saveVerifier($accountId, $rotatedSalt, $rotatedVerifier);

        $rotated = $accounts->findByUsername($this->username);
        self::assertNotNull($rotated);
        self::assertSame($rotatedSalt, $rotated->salt, 'Rotated salt must round-trip byte-exactly.');
        self::assertSame($rotatedVerifier, $rotated->verifier, 'Rotated verifier must round-trip byte-exactly.');
        self::assertTrue(
            Srp6Verifier::verify($this->username, 'NewPass99', $rotated->salt, $rotated->verifier),
        );
        self::assertFalse(
            Srp6Verifier::verify($this->username, 'Pass1234', $rotated->salt, $rotated->verifier),
        );

        return $accountId;
    }

    private function runSessionCycle(PDO $cmsPdo, int $accountId): void
    {
        $sessions = new PdoSessionRepository($cmsPdo);

        $now = self::nowUtcTruncatedToSeconds();
        $tokenHash = hash('sha256', 'pdo-session-token-' . $this->username);
        $csrfHash = hash('sha256', 'pdo-csrf-token-' . $this->username);
        $record = new SessionRecord(
            tokenHash: $tokenHash,
            accountId: $accountId,
            authMethod: 'password',
            csrfTokenHash: $csrfHash,
            createdAt: $now,
            lastActivityAt: $now,
            idleExpiresAt: $now->modify('+14400 seconds'),
            absoluteExpiresAt: $now->modify('+604800 seconds'),
            stepUpAt: null,
        );

        $sessions->create($record);

        $found = $sessions->findByTokenHash($tokenHash);
        self::assertNotNull($found);
        self::assertSame($tokenHash, $found->tokenHash);
        self::assertSame($accountId, $found->accountId);
        self::assertSame('password', $found->authMethod);
        self::assertSame($csrfHash, $found->csrfTokenHash);
        self::assertSame($record->createdAt->getTimestamp(), $found->createdAt->getTimestamp());
        self::assertSame($record->lastActivityAt->getTimestamp(), $found->lastActivityAt->getTimestamp());
        self::assertSame($record->idleExpiresAt->getTimestamp(), $found->idleExpiresAt->getTimestamp());
        self::assertSame($record->absoluteExpiresAt->getTimestamp(), $found->absoluteExpiresAt->getTimestamp());
        self::assertNull($found->stepUpAt);

        $touchedAt = $now->modify('+600 seconds');
        $newCsrfHash = hash('sha256', 'pdo-csrf-token-rotated-' . $this->username);
        $updated = $found
            ->withActivity($touchedAt, $touchedAt->modify('+14400 seconds'))
            ->withCsrfTokenHash($newCsrfHash)
            ->withStepUpAt($touchedAt);
        $sessions->update($updated);

        $afterUpdate = $sessions->findByTokenHash($tokenHash);
        self::assertNotNull($afterUpdate);
        self::assertSame($newCsrfHash, $afterUpdate->csrfTokenHash);
        self::assertSame($touchedAt->getTimestamp(), $afterUpdate->lastActivityAt->getTimestamp());
        self::assertSame(
            $touchedAt->modify('+14400 seconds')->getTimestamp(),
            $afterUpdate->idleExpiresAt->getTimestamp(),
        );
        self::assertNotNull($afterUpdate->stepUpAt);
        self::assertSame($touchedAt->getTimestamp(), $afterUpdate->stepUpAt->getTimestamp());

        $otherTokenHash = hash('sha256', 'pdo-session-token-other-' . $this->username);
        $sessions->create(new SessionRecord(
            tokenHash: $otherTokenHash,
            accountId: $accountId,
            authMethod: 'password',
            csrfTokenHash: null,
            createdAt: $now,
            lastActivityAt: $now,
            idleExpiresAt: $now->modify('+14400 seconds'),
            absoluteExpiresAt: $now->modify('+604800 seconds'),
        ));

        $sessions->deleteAllForAccount($accountId, $tokenHash);
        self::assertNotNull($sessions->findByTokenHash($tokenHash));
        self::assertNull($sessions->findByTokenHash($otherTokenHash));

        $sessions->deleteByTokenHash($tokenHash);
        self::assertNull($sessions->findByTokenHash($tokenHash));
    }

    private function runTokenCycle(PDO $cmsPdo): void
    {
        $tokens = new PdoTokenRepository($cmsPdo);

        $now = self::nowUtcTruncatedToSeconds();
        $expiresAt = $now->modify('+1800 seconds');
        $tokenHash = hash('sha256', 'pdo-reset-token-' . $this->username);

        $id = $tokens->save($this->username, TokenPurpose::PasswordReset, $tokenHash, $expiresAt);
        self::assertGreaterThan(0, $id);

        $found = $tokens->findActive($this->username, TokenPurpose::PasswordReset, $tokenHash);
        self::assertNotNull($found);
        self::assertSame($id, $found->id);
        self::assertSame($this->username, $found->username);
        self::assertSame(TokenPurpose::PasswordReset, $found->purpose);
        self::assertSame($tokenHash, $found->tokenHash);
        self::assertSame($expiresAt->getTimestamp(), $found->expiresAt->getTimestamp());
        self::assertNull($found->consumedAt);

        self::assertNull(
            $tokens->findActive($this->username, TokenPurpose::EmailVerification, $tokenHash),
        );

        $byHash = $tokens->findActiveByHash(TokenPurpose::PasswordReset, $tokenHash);
        self::assertNotNull($byHash);
        self::assertSame($id, $byHash->id);
        self::assertSame($this->username, $byHash->username);
        self::assertNull(
            $tokens->findActiveByHash(TokenPurpose::EmailVerification, $tokenHash),
        );
        self::assertNull(
            $tokens->findActiveByHash(TokenPurpose::PasswordReset, hash('sha256', 'no-such-token-' . $this->username)),
        );

        self::assertTrue($tokens->consume($id));
        self::assertFalse($tokens->consume($id));
        self::assertNull(
            $tokens->findActive($this->username, TokenPurpose::PasswordReset, $tokenHash),
        );
        self::assertNull(
            $tokens->findActiveByHash(TokenPurpose::PasswordReset, $tokenHash),
        );

        $supersededHash = hash('sha256', 'pdo-superseded-token-' . $this->username);
        $tokens->save($this->username, TokenPurpose::PasswordReset, $supersededHash, $expiresAt);
        self::assertNotNull(
            $tokens->findActiveByHash(TokenPurpose::PasswordReset, $supersededHash),
        );
        $tokens->deleteActiveForUsername($this->username, TokenPurpose::PasswordReset);
        self::assertNull(
            $tokens->findActiveByHash(TokenPurpose::PasswordReset, $supersededHash),
        );

        $expiredHash = hash('sha256', 'pdo-expired-token-' . $this->username);
        $expiredId = $tokens->save(
            $this->username,
            TokenPurpose::EmailVerification,
            $expiredHash,
            $now->modify('-60 seconds'),
        );
        self::assertNull(
            $tokens->findActive($this->username, TokenPurpose::EmailVerification, $expiredHash),
        );
        self::assertFalse(
            $tokens->consume($expiredId),
            'An expired unconsumed token must not be consumed.',
        );

        $deleted = $tokens->deleteExpired();
        self::assertGreaterThanOrEqual(1, $deleted);
    }

    private function cleanup(): void
    {
        if ($this->cmsPdo !== null && $this->accountId !== null) {
            try {
                $statement = $this->cmsPdo->prepare('DELETE FROM sessions WHERE account_id = ?');
                $statement->bindValue(1, $this->accountId, PDO::PARAM_INT);
                $statement->execute();
            } catch (Throwable) {
                // The account row below is the primary cleanup target.
            }
        }

        if ($this->cmsPdo !== null && $this->username !== '') {

            try {
                $statement = $this->cmsPdo->prepare('DELETE FROM token_records WHERE username = ?');
                $statement->bindValue(1, $this->username, PDO::PARAM_STR);
                $statement->execute();
            } catch (Throwable) {
                // The account row below is the primary cleanup target.
            }
        }

        if ($this->acorePdo !== null && $this->username !== '') {
            try {
                $statement = $this->acorePdo->prepare('DELETE FROM account WHERE username = ?');
                $statement->bindValue(1, $this->username, PDO::PARAM_STR);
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
