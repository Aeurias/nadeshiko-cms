<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth\Passkey;

use App\Auth\Passkey\PasskeyCredentialRecord;
use App\Auth\Passkey\PasskeyCredentialRepositoryInterface;
use DateTimeImmutable;

/**
 * In-memory PasskeyCredentialRepositoryInterface for service
 * tests. Mirrors the PDO semantics that matter here:
 * ownership-checked rename/delete, newest-first listing
 * capped at 50, and touchSignCount rewriting the stored row.
 */
final class FakePasskeyCredentialRepository implements PasskeyCredentialRepositoryInterface
{
    /**
     * @var array<int, PasskeyCredentialRecord>
     */
    public array $records = [];

    private int $nextId = 1;

    public function create(
        int $accountId,
        string $credentialId,
        string $publicKeyCose,
        int $signCount,
        array $transports,
        ?string $name,
        DateTimeImmutable $createdAt,
    ): int {
        $id = $this->nextId++;
        $this->records[$id] = new PasskeyCredentialRecord(
            id: $id,
            accountId: $accountId,
            credentialId: $credentialId,
            publicKeyCose: $publicKeyCose,
            signCount: $signCount,
            transports: $transports,
            name: $name,
            createdAt: $createdAt,
            lastUsedAt: null,
        );

        return $id;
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

    public function listForAccount(int $accountId): array
    {
        $owned = [];
        foreach ($this->records as $record) {
            if ($record->accountId === $accountId) {
                $owned[] = $record;
            }
        }

        return array_slice(array_reverse($owned), 0, 50);
    }

    public function rename(int $id, int $accountId, string $name): bool
    {
        $record = $this->records[$id] ?? null;
        if ($record === null || $record->accountId !== $accountId) {
            return false;
        }

        $this->records[$id] = new PasskeyCredentialRecord(
            id: $record->id,
            accountId: $record->accountId,
            credentialId: $record->credentialId,
            publicKeyCose: $record->publicKeyCose,
            signCount: $record->signCount,
            transports: $record->transports,
            name: $name,
            createdAt: $record->createdAt,
            lastUsedAt: $record->lastUsedAt,
        );

        return true;
    }

    public function delete(int $id, int $accountId): bool
    {
        $record = $this->records[$id] ?? null;
        if ($record === null || $record->accountId !== $accountId) {
            return false;
        }

        unset($this->records[$id]);

        return true;
    }

    public function touchSignCount(string $credentialId, int $signCount, DateTimeImmutable $now): void
    {
        foreach ($this->records as $id => $record) {
            if ($record->credentialId !== $credentialId) {
                continue;
            }

            $this->records[$id] = new PasskeyCredentialRecord(
                id: $record->id,
                accountId: $record->accountId,
                credentialId: $record->credentialId,
                publicKeyCose: $record->publicKeyCose,
                signCount: $signCount,
                transports: $record->transports,
                name: $record->name,
                createdAt: $record->createdAt,
                lastUsedAt: $now,
            );
        }
    }
}
