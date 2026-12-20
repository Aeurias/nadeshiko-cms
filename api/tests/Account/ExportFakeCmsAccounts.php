<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Account;

use App\Auth\CmsAccountRecord;
use App\Auth\CmsAccountRepositoryInterface;
use App\Auth\CmsAccountSource;
use DateTimeImmutable;

final class ExportFakeCmsAccounts implements CmsAccountRepositoryInterface
{
    public ?CmsAccountRecord $record = null;

    public function findByAccountId(int $accountId): ?CmsAccountRecord
    {
        return $this->record !== null && $this->record->accountId === $accountId ? $this->record : null;
    }

    public function ensureForAccount(int $accountId, CmsAccountSource $source): CmsAccountRecord
    {
        return $this->record ?? new CmsAccountRecord(
            id: 1,
            accountId: $accountId,
            source: $source,
            email: null,
            pendingEmail: null,
            emailVerifiedAt: null,
            verifiedEmail: null,
            createdAt: new DateTimeImmutable('2026-12-16 12:00:00 UTC'),
            claimedAt: null,
            lastLoginAt: null,
            updatedAt: new DateTimeImmutable('2026-12-16 12:00:00 UTC'),
        );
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

    public function touchLogin(int $accountId, DateTimeImmutable $now): void
    {
    }

    public function clearPendingEmail(int $accountId): void
    {
    }

    public function deleteForAccount(int $accountId): void
    {
        if ($this->record !== null && $this->record->accountId === $accountId) {
            $this->record = null;
        }
    }
}
