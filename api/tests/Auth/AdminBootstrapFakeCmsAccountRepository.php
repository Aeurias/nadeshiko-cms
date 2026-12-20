<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth;

use App\Auth\CmsAccountRecord;
use App\Auth\CmsAccountRepositoryInterface;
use App\Auth\CmsAccountSource;
use DateTimeImmutable;

/**
 * In-memory CMS accounts for the admin bootstrap tests.
 *
 * Only findByAccountId() is exercised by the service; the other
 * methods keep the fake faithful to the interface contract.
 */
final class AdminBootstrapFakeCmsAccountRepository implements CmsAccountRepositoryInterface
{
    /** @var array<int, CmsAccountRecord> */
    public array $byAccountId = [];

    private int $nextId = 1;

    public function __construct(
        private readonly DateTimeImmutable $now,
    ) {
    }

    public function findByAccountId(int $accountId): ?CmsAccountRecord
    {
        return $this->byAccountId[$accountId] ?? null;
    }

    public function ensureForAccount(int $accountId, CmsAccountSource $source): CmsAccountRecord
    {
        $existing = $this->byAccountId[$accountId] ?? null;
        if ($existing !== null) {
            return $existing;
        }

        $record = new CmsAccountRecord(
            id: $this->nextId++,
            accountId: $accountId,
            source: $source,
            email: null,
            pendingEmail: null,
            emailVerifiedAt: null,
            verifiedEmail: null,
            createdAt: $this->now,
            claimedAt: null,
            lastLoginAt: null,
            updatedAt: $this->now,
        );
        $this->byAccountId[$accountId] = $record;

        return $record;
    }

    public function findByVerifiedEmail(string $email): ?CmsAccountRecord
    {
        foreach ($this->byAccountId as $record) {
            if ($record->verifiedEmail === $email) {
                return $record;
            }
        }

        return null;
    }

    public function savePendingEmail(int $accountId, string $email): void
    {
        $record = $this->byAccountId[$accountId] ?? null;
        if ($record === null) {
            return;
        }

        $this->byAccountId[$accountId] = new CmsAccountRecord(
            id: $record->id,
            accountId: $record->accountId,
            source: $record->source,
            email: $record->email,
            pendingEmail: $email,
            emailVerifiedAt: $record->emailVerifiedAt,
            verifiedEmail: $record->verifiedEmail,
            createdAt: $record->createdAt,
            claimedAt: $record->claimedAt,
            lastLoginAt: $record->lastLoginAt,
            updatedAt: $record->updatedAt,
        );
    }

    public function promoteVerifiedEmail(
        int $accountId,
        string $email,
        DateTimeImmutable $now,
    ): bool {
        $holder = $this->findByVerifiedEmail($email);
        $record = $this->byAccountId[$accountId] ?? null;
        if ($record === null || ($holder !== null && $holder->accountId !== $accountId)) {
            return false;
        }

        $this->byAccountId[$accountId] = new CmsAccountRecord(
            id: $record->id,
            accountId: $record->accountId,
            source: $record->source,
            email: $email,
            pendingEmail: null,
            emailVerifiedAt: $now,
            verifiedEmail: $email,
            createdAt: $record->createdAt,
            claimedAt: $record->claimedAt ?? $now,
            lastLoginAt: $record->lastLoginAt,
            updatedAt: $now,
        );

        return true;
    }

    public function deleteForAccount(int $accountId): void
    {
    }

    public function touchLogin(int $accountId, DateTimeImmutable $now): void
    {
        $record = $this->byAccountId[$accountId] ?? null;
        if ($record !== null) {
            $this->byAccountId[$accountId] = new CmsAccountRecord(
                id: $record->id,
                accountId: $record->accountId,
                source: $record->source,
                email: $record->email,
                pendingEmail: $record->pendingEmail,
                emailVerifiedAt: $record->emailVerifiedAt,
                verifiedEmail: $record->verifiedEmail,
                createdAt: $record->createdAt,
                claimedAt: $record->claimedAt,
                lastLoginAt: $now,
                updatedAt: $now,
            );
        }
    }

    public function clearPendingEmail(int $accountId): void
    {
        $record = $this->byAccountId[$accountId] ?? null;
        if ($record !== null) {
            $this->byAccountId[$accountId] = new CmsAccountRecord(
                id: $record->id,
                accountId: $record->accountId,
                source: $record->source,
                email: $record->email,
                pendingEmail: null,
                emailVerifiedAt: $record->emailVerifiedAt,
                verifiedEmail: $record->verifiedEmail,
                createdAt: $record->createdAt,
                claimedAt: $record->claimedAt,
                lastLoginAt: $record->lastLoginAt,
                updatedAt: $record->updatedAt,
            );
        }
    }

    public function addCmsAccount(int $accountId, ?DateTimeImmutable $emailVerifiedAt): CmsAccountRecord
    {
        $email = 'user' . $accountId . '@example.test';
        $record = new CmsAccountRecord(
            id: $this->nextId++,
            accountId: $accountId,
            source: CmsAccountSource::Claim,
            email: $emailVerifiedAt === null ? null : $email,
            pendingEmail: $emailVerifiedAt === null ? $email : null,
            emailVerifiedAt: $emailVerifiedAt,
            verifiedEmail: $emailVerifiedAt === null ? null : $email,
            createdAt: $this->now,
            claimedAt: $emailVerifiedAt,
            lastLoginAt: null,
            updatedAt: $this->now,
        );
        $this->byAccountId[$accountId] = $record;

        return $record;
    }
}
