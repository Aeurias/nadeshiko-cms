<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth\OAuth;

use App\Auth\CmsAccountRecord;
use App\Auth\CmsAccountRepositoryInterface;
use App\Auth\CmsAccountSource;
use DateTimeImmutable;

final class FakeCmsAccountRepository implements CmsAccountRepositoryInterface
{
    public function __construct(
        private readonly bool $verified,
    ) {
    }

    public function findByAccountId(int $accountId): ?CmsAccountRecord
    {
        return $accountId === 42 ? $this->record($accountId) : null;
    }

    public function ensureForAccount(int $accountId, CmsAccountSource $source): CmsAccountRecord
    {
        return $this->record($accountId);
    }

    public function findByVerifiedEmail(string $email): ?CmsAccountRecord
    {
        return null;
    }

    public function savePendingEmail(int $accountId, string $email): void
    {
    }

    public function promoteVerifiedEmail(int $accountId, string $email, DateTimeImmutable $now): bool
    {
        return false;
    }

    public function deleteForAccount(int $accountId): void
    {
    }

    public function touchLogin(int $accountId, DateTimeImmutable $now): void
    {
    }

    public function clearPendingEmail(int $accountId): void
    {
    }

    private function record(int $accountId): CmsAccountRecord
    {
        $now = new DateTimeImmutable('2026-12-16 12:00:00 UTC');

        return new CmsAccountRecord(
            id: 1,
            accountId: $accountId,
            source: CmsAccountSource::Claim,
            email: $this->verified ? 'user@example.com' : null,
            pendingEmail: null,
            emailVerifiedAt: $this->verified ? $now : null,
            verifiedEmail: $this->verified ? 'user@example.com' : null,
            createdAt: $now,
            claimedAt: null,
            lastLoginAt: null,
            updatedAt: $now,
        );
    }
}
