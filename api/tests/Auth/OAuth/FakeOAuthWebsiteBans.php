<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth\OAuth;

use App\Auth\WebsiteBanRecord;
use App\Auth\WebsiteBanRepositoryInterface;
use DateTimeImmutable;

final class FakeOAuthWebsiteBans implements WebsiteBanRepositoryInterface
{
    public int $checks = 0;

    public function __construct(private readonly bool $banned)
    {
    }

    public function ban(int $accountId, ?string $reason, int $bannedBy, DateTimeImmutable $now, ?DateTimeImmutable $expiresAt): void
    {
    }

    public function unban(int $accountId): void
    {
    }

    public function find(int $accountId): ?WebsiteBanRecord
    {
        return null;
    }

    public function isBanned(int $accountId, DateTimeImmutable $now): bool
    {
        $this->checks++;

        return $this->banned;
    }

    public function listActive(DateTimeImmutable $now, int $limit = 50): array
    {
        return [];
    }
}
