<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\Auth\Passkey\PasskeyCredentialRecord;
use App\Auth\Passkey\PasskeyCredentialRepositoryInterface;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__ . '/../../bin/erase-account.php';

/**
 * The erasure script deletes passkeys through listForAccount(),
 * which is capped at 50 rows. These tests prove the deletion keeps
 * fetching batches until the account has none left.
 */
final class EraseAccountTest extends TestCase
{
    public function testDeletesEveryPasskeyBeyondTheFiftyRowListingCap(): void
    {
        $passkeys = new CappedPasskeyRepository(50);
        $passkeys->seed(42, 137);
        $passkeys->seed(99, 3);

        /** @phpstan-ignore function.notFound */
        $deleted = \eraseAllPasskeys($passkeys, 42);

        self::assertSame(137, $deleted);
        self::assertSame(0, $passkeys->remainingFor(42));
        self::assertSame(3, $passkeys->remainingFor(99));
        self::assertGreaterThan(2, $passkeys->listCalls);
    }

    public function testFailsInsteadOfLoopingWhenTheCappedListingCannotDelete(): void
    {
        $passkeys = new CappedPasskeyRepository(50, refusesDeletes: true);
        $passkeys->seed(42, 51);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Passkey erasure made no progress.');

        /** @phpstan-ignore function.notFound */
        \eraseAllPasskeys($passkeys, 42);
    }

    public function testParsesConfirmFlagAndTrimmedUsername(): void
    {
        /** @phpstan-ignore function.notFound */
        $parsed = \parseEraseAccountArguments(['--confirm', ' PlayerOne '], 'Usage');

        self::assertSame(['username' => 'PlayerOne', 'confirm' => true], $parsed);
    }

    public function testRejectsUnknownOptionsAndInvalidUsernames(): void
    {
        foreach ([['PlayerOne', '--unknown'], ['bad:name']] as $arguments) {
            [$status, $stdout, $stderr] = $this->runEraseAccount($arguments);

            self::assertSame(2, $status);
            self::assertSame('', $stdout);
            self::assertStringContainsString('Usage: php bin/erase-account.php', $stderr);
        }
    }

    public function testHelpPrintsUsageAndReturnsZero(): void
    {
        [$status, $stdout, $stderr] = $this->runEraseAccount(['--help']);

        self::assertSame(0, $status);
        self::assertStringContainsString('Usage: php bin/erase-account.php', $stdout);
        self::assertSame('', $stderr);
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string, string}
     */
    private function runEraseAccount(array $arguments): array
    {
        $script = dirname(__DIR__, 2) . '/bin/erase-account.php';
        $process = proc_open(
            [PHP_BINARY, $script, ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }
}

final class CappedPasskeyRepository implements PasskeyCredentialRepositoryInterface
{
    /**
     * @var array<int, PasskeyCredentialRecord>
     */
    private array $records = [];

    private int $nextId = 1;

    public int $listCalls = 0;

    public function __construct(
        private readonly int $cap,
        private readonly bool $refusesDeletes = false,
    ) {
    }

    public function seed(int $accountId, int $count): void
    {
        $createdAt = new DateTimeImmutable('2026-09-03 12:00:00', new DateTimeZone('UTC'));

        for ($index = 1; $index <= $count; $index++) {
            $id = $this->nextId++;
            $this->records[$id] = new PasskeyCredentialRecord(
                id: $id,
                accountId: $accountId,
                credentialId: 'credential-' . $id,
                publicKeyCose: 'key-' . $id,
                signCount: 0,
                transports: [],
                name: null,
                createdAt: $createdAt->modify('+' . $id . ' seconds'),
                lastUsedAt: null,
            );
        }
    }

    public function remainingFor(int $accountId): int
    {
        return count(array_filter(
            $this->records,
            static fn (PasskeyCredentialRecord $record): bool => $record->accountId === $accountId,
        ));
    }

    public function create(
        int $accountId,
        string $credentialId,
        string $publicKeyCose,
        int $signCount,
        array $transports,
        ?string $name,
        DateTimeImmutable $createdAt,
    ): int {
        throw new LogicException('Not used by the erasure test.');
    }

    public function findByCredentialId(string $credentialId): ?PasskeyCredentialRecord
    {
        foreach ($this->records as $record) {
            if ($record->credentialId === $credentialId) {
                return $record;
            }
        }

        return null;
    }

    /**
     * @return list<PasskeyCredentialRecord>
     */
    public function listForAccount(int $accountId): array
    {
        $this->listCalls++;

        $matching = [];
        foreach ($this->records as $record) {
            if ($record->accountId === $accountId) {
                $matching[] = $record;
            }
        }

        return array_slice($matching, 0, $this->cap);
    }

    public function rename(int $id, int $accountId, string $name): bool
    {
        return false;
    }

    public function delete(int $id, int $accountId): bool
    {
        if ($this->refusesDeletes) {
            return false;
        }

        $record = $this->records[$id] ?? null;
        if ($record === null || $record->accountId !== $accountId) {
            return false;
        }

        unset($this->records[$id]);

        return true;
    }

    public function touchSignCount(string $credentialId, int $signCount, DateTimeImmutable $now): void
    {
    }
}
