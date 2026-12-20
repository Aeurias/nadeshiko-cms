<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App\Support;

use App\Auth\SecurityEventType;
use App\Auth\WebsiteBanRecord;
use App\Auth\WebsiteBanRepositoryInterface;
use DateTimeImmutable;
use App\RateLimit\RateLimitScope;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Tests\App\Support\FakeRateLimiter;
use App\Tests\App\Support\FakeSecurityEventRepository;
use App\Tests\App\Support\HandlerTestCase;
use Slim\App as SlimApplication;

final class FakeWebsiteBans implements WebsiteBanRepositoryInterface
{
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
        return $this->banned;
    }

    public function listActive(DateTimeImmutable $now, int $limit = 50): array
    {
        return [];
    }
}
