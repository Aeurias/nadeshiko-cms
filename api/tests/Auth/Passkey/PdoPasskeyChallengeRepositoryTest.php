<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth\Passkey;

use App\Auth\Passkey\PdoPasskeyChallengeRepository;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * SQLite proof for PdoPasskeyChallengeRepository.
 *
 * Same standard-SQL arrangement as the credential
 * repository test: an in-memory SQLite schema mirrors
 * database/014. The behaviours under test are the ceremony
 * contract: single use, purpose scoping, expiry, and the
 * distinction between a valid pre-login authentication
 * challenge (null account) and an invalid presentation.
 */
final class PdoPasskeyChallengeRepositoryTest extends TestCase
{
    private PDO $pdo;

    private PdoPasskeyChallengeRepository $repository;

    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $this->pdo->exec(
            'CREATE TABLE passkey_challenges ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT,'
            . ' account_id INTEGER NULL,'
            . ' purpose TEXT NOT NULL,'
            . ' challenge BLOB NOT NULL,'
            . ' expires_at TEXT NOT NULL,'
            . ' created_at TEXT NOT NULL'
            . ')',
        );
        $this->repository = new PdoPasskeyChallengeRepository($this->pdo);
        $this->now = new DateTimeImmutable('2026-09-03 12:00:00', new DateTimeZone('UTC'));
    }

    public function testConsumeReturnsRegistrationRecordOnce(): void
    {
        $challenge = random_bytes(32);
        $this->repository->save(42, 'registration', $challenge, $this->now->modify('+300 seconds'));

        $record = $this->repository->consume($challenge, 'registration', $this->now);

        self::assertNotNull($record);
        self::assertSame(42, $record->accountId);
        self::assertSame('registration', $record->purpose);
        self::assertSame($challenge, $record->challenge);

        self::assertNull(
            $this->repository->consume($challenge, 'registration', $this->now),
            'A consumed challenge must never be usable twice.',
        );
    }

    public function testConsumeDistinguishesNullAccountAuthenticationChallengeFromInvalid(): void
    {
        $challenge = random_bytes(32);
        $this->repository->save(null, 'authentication', $challenge, $this->now->modify('+300 seconds'));

        $record = $this->repository->consume($challenge, 'authentication', $this->now);

        self::assertNotNull($record, 'A valid pre-login challenge has a null account but is still a consume hit.');
        self::assertNull($record->accountId);
        self::assertNull($this->repository->consume(random_bytes(32), 'authentication', $this->now));
    }

    public function testConsumeIsPurposeScoped(): void
    {
        $challenge = random_bytes(32);
        $this->repository->save(42, 'registration', $challenge, $this->now->modify('+300 seconds'));

        self::assertNull($this->repository->consume($challenge, 'authentication', $this->now));
        self::assertNotNull(
            $this->repository->consume($challenge, 'registration', $this->now),
            'A wrong-purpose consume attempt must not burn the challenge.',
        );
    }

    public function testConsumeRejectsAndRemovesExpiredChallenge(): void
    {
        $challenge = random_bytes(32);
        $this->repository->save(42, 'registration', $challenge, $this->now->modify('-1 second'));

        self::assertNull($this->repository->consume($challenge, 'registration', $this->now));
        self::assertSame(
            0,
            $this->repository->deleteExpired($this->now),
            'Consuming an expired challenge removes its row.',
        );
    }

    public function testChallengeIsInvalidAtItsExpiryInstant(): void
    {
        $challenge = random_bytes(32);
        $this->repository->save(42, 'registration', $challenge, $this->now);

        self::assertNull($this->repository->consume($challenge, 'registration', $this->now));
    }

    public function testDeleteExpiredSweepsOnlyExpiredRows(): void
    {
        $this->repository->save(42, 'registration', random_bytes(32), $this->now->modify('-60 seconds'));
        $this->repository->save(42, 'registration', random_bytes(32), $this->now->modify('+60 seconds'));
        $this->repository->save(null, 'authentication', random_bytes(32), $this->now->modify('-60 seconds'));

        self::assertSame(2, $this->repository->deleteExpired($this->now));
        self::assertSame(0, $this->repository->deleteExpired($this->now));
    }

    public function testBinaryChallengeRoundTrips(): void
    {
        $challenge = "\x00\xff" . random_bytes(30);
        $this->repository->save(7, 'authentication', $challenge, $this->now->modify('+300 seconds'));

        $record = $this->repository->consume($challenge, 'authentication', $this->now);

        self::assertNotNull($record);
        self::assertSame($challenge, $record->challenge);
    }
}
