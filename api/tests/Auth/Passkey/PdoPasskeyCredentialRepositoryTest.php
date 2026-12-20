<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth\Passkey;

use App\Auth\Passkey\PdoPasskeyCredentialRepository;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * SQLite proof for PdoPasskeyCredentialRepository.
 *
 * The repository speaks standard prepared SQL, so the same
 * code runs against an in-memory SQLite database whose
 * schema mirrors database/013 with BLOB affinity. Binary
 * round-trips are asserted with NUL and 0xFF bytes because
 * credential ids and COSE keys are raw bytes end to end.
 */
final class PdoPasskeyCredentialRepositoryTest extends TestCase
{
    private PDO $pdo;

    private PdoPasskeyCredentialRepository $repository;

    private DateTimeImmutable $createdAt;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $this->pdo->exec(
            'CREATE TABLE passkey_credentials ('
            . ' id INTEGER PRIMARY KEY AUTOINCREMENT,'
            . ' account_id INTEGER NOT NULL,'
            . ' credential_id BLOB NOT NULL UNIQUE,'
            . ' public_key_cose BLOB NOT NULL,'
            . ' sign_count INTEGER NOT NULL DEFAULT 0,'
            . ' transports TEXT NULL,'
            . ' name TEXT NULL,'
            . ' created_at TEXT NOT NULL,'
            . ' last_used_at TEXT NULL'
            . ')',
        );
        $this->repository = new PdoPasskeyCredentialRepository($this->pdo);
        $this->createdAt = new DateTimeImmutable('2026-09-03 12:00:00', new DateTimeZone('UTC'));
    }

    public function testCreateRoundTripsBinaryCredentialAndKey(): void
    {
        $credentialId = "\x00\x01\xffcredential-id-bytes\x00";
        $publicKeyCose = "\xa5\x01\x02\x03\x20\x01\x21\x20\x58\x20" . str_repeat("\x00\xab", 16);

        $id = $this->repository->create(
            42,
            $credentialId,
            $publicKeyCose,
            7,
            ['internal', 'hybrid'],
            'Laptop key',
            $this->createdAt,
        );

        self::assertGreaterThanOrEqual(1, $id);

        $record = $this->repository->findByCredentialId($credentialId);
        self::assertNotNull($record);
        self::assertSame($id, $record->id);
        self::assertSame(42, $record->accountId);
        self::assertSame($credentialId, $record->credentialId);
        self::assertSame($publicKeyCose, $record->publicKeyCose);
        self::assertSame(7, $record->signCount);
        self::assertSame(['internal', 'hybrid'], $record->transports);
        self::assertSame('Laptop key', $record->name);
        self::assertSame('2026-09-03 12:00:00', $record->createdAt->format('Y-m-d H:i:s'));
        self::assertNull($record->lastUsedAt);
    }

    public function testCreateWithNoTransportsStoresEmptyList(): void
    {
        $this->repository->create(42, 'cred-no-transports', 'key-bytes', 0, [], null, $this->createdAt);

        $record = $this->repository->findByCredentialId('cred-no-transports');
        self::assertNotNull($record);
        self::assertSame([], $record->transports);
        self::assertNull($record->name);
    }

    public function testFindByCredentialIdReturnsNullForUnknownCredential(): void
    {
        self::assertNull($this->repository->findByCredentialId('missing'));
    }

    public function testListForAccountIsNewestFirstAndScopedToAccount(): void
    {
        $first = $this->repository->create(
            42,
            'cred-first',
            'key-1',
            0,
            [],
            null,
            $this->createdAt,
        );
        $second = $this->repository->create(
            42,
            'cred-second',
            'key-2',
            0,
            [],
            null,
            $this->createdAt->modify('+60 seconds'),
        );
        $this->repository->create(99, 'cred-other-account', 'key-3', 0, [], null, $this->createdAt);

        $listed = $this->repository->listForAccount(42);

        self::assertCount(2, $listed);
        self::assertSame($second, $listed[0]->id);
        self::assertSame($first, $listed[1]->id);
    }

    public function testRenameRequiresOwnership(): void
    {
        $id = $this->repository->create(42, 'cred-rename', 'key', 0, [], null, $this->createdAt);

        self::assertFalse($this->repository->rename($id, 99, 'Stolen label'));
        self::assertTrue($this->repository->rename($id, 42, 'Phone'));
        self::assertFalse($this->repository->rename(9999, 42, 'Missing'));

        $record = $this->repository->findByCredentialId('cred-rename');
        self::assertNotNull($record);
        self::assertSame('Phone', $record->name);
    }

    public function testDeleteRequiresOwnership(): void
    {
        $id = $this->repository->create(42, 'cred-delete', 'key', 0, [], null, $this->createdAt);

        self::assertFalse($this->repository->delete($id, 99));
        self::assertNotNull($this->repository->findByCredentialId('cred-delete'));

        self::assertTrue($this->repository->delete($id, 42));
        self::assertNull($this->repository->findByCredentialId('cred-delete'));
        self::assertFalse($this->repository->delete($id, 42));
    }

    public function testTouchSignCountStoresCounterAndUseTime(): void
    {
        $this->repository->create(42, 'cred-touch', 'key', 3, [], null, $this->createdAt);
        $now = $this->createdAt->modify('+3600 seconds');

        $this->repository->touchSignCount('cred-touch', 9, $now);

        $record = $this->repository->findByCredentialId('cred-touch');
        self::assertNotNull($record);
        self::assertSame(9, $record->signCount);
        self::assertNotNull($record->lastUsedAt);
        self::assertSame('2026-09-03 13:00:00', $record->lastUsedAt->format('Y-m-d H:i:s'));
    }

    public function testTouchSignCountDoesNotRegressCounterOrUseTime(): void
    {
        $this->repository->create(42, 'cred-monotonic', 'key', 5, [], null, $this->createdAt);
        $this->repository->touchSignCount('cred-monotonic', 9, $this->createdAt->modify('+3600 seconds'));

        $this->repository->touchSignCount('cred-monotonic', 3, $this->createdAt->modify('+1800 seconds'));

        $record = $this->repository->findByCredentialId('cred-monotonic');
        self::assertNotNull($record);
        self::assertSame(9, $record->signCount);
        self::assertNotNull($record->lastUsedAt);
        self::assertSame('2026-09-03 13:00:00', $record->lastUsedAt->format('Y-m-d H:i:s'));
    }

    public function testTouchSignCountStampsUseTimeForAnUnchangedZeroCounter(): void
    {
        $this->repository->create(42, 'cred-no-counter', 'key', 0, [], null, $this->createdAt);
        $now = $this->createdAt->modify('+3600 seconds');

        $this->repository->touchSignCount('cred-no-counter', 0, $now);

        $record = $this->repository->findByCredentialId('cred-no-counter');
        self::assertNotNull($record);
        self::assertSame(0, $record->signCount);
        self::assertNotNull($record->lastUsedAt);
        self::assertSame('2026-09-03 13:00:00', $record->lastUsedAt->format('Y-m-d H:i:s'));
    }
}
