<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth;

use App\Auth\AdminAccountRecord;
use App\Auth\AdminAccountRepositoryInterface;
use DateTimeImmutable;

/**
 * In-memory admin rows for the admin bootstrap tests.
 *
 * A repeat grant mirrors the PDO upsert: the original
 * granted_by wins whenever one is recorded, and the original
 * granted_at always wins.
 */
final class AdminBootstrapFakeAdminRepository implements AdminAccountRepositoryInterface
{
    /** @var array<int, AdminAccountRecord> */
    public array $recordsByAccountId = [];

    public function isAdmin(int $accountId): bool
    {
        return isset($this->recordsByAccountId[$accountId]);
    }

    public function grant(int $accountId, ?string $grantedBy, DateTimeImmutable $now): void
    {
        $existing = $this->recordsByAccountId[$accountId] ?? null;
        if ($existing !== null) {
            $this->recordsByAccountId[$accountId] = new AdminAccountRecord(
                $accountId,
                $existing->grantedBy ?? $grantedBy,
                $existing->grantedAt,
            );

            return;
        }

        $this->recordsByAccountId[$accountId] = new AdminAccountRecord(
            $accountId,
            $grantedBy,
            $now,
        );
    }

    public function revoke(int $accountId): void
    {
        unset($this->recordsByAccountId[$accountId]);
    }

    public function listAdminIds(): array
    {
        $ids = array_keys($this->recordsByAccountId);
        sort($ids);

        return $ids;
    }

    public function recordFor(int $accountId): ?AdminAccountRecord
    {
        return $this->recordsByAccountId[$accountId] ?? null;
    }
}
