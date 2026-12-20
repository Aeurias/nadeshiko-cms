<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App\Support;

use App\RateLimit\RateLimitDecision;
use App\RateLimit\RateLimiterInterface;
use DateTimeImmutable;

final class FakeRateLimiter implements RateLimiterInterface
{
    /**
     * @var array<string, int>
     */
    public array $blockedRetryAfter = [];

    /**
     * @var list<array{scope: string, identifier: string}>
     */
    public array $checks = [];

    /**
     * @var list<array{scope: string, identifier: string}>
     */
    public array $failures = [];

    /**
     * @var list<array{scope: string, identifier: string}>
     */
    public array $successes = [];

    /**
     * @var list<array{scope: string, key: string}>
     */
    public array $clearedBuckets = [];

    public function check(string $scope, string $identifier): RateLimitDecision
    {
        $this->checks[] = ['scope' => $scope, 'identifier' => $identifier];
        $retryAfter = $this->blockedRetryAfter[$scope] ?? null;
        if ($retryAfter !== null) {
            return new RateLimitDecision(allowed: false, retryAfterSeconds: $retryAfter, attempts: 3);
        }

        return new RateLimitDecision(allowed: true, retryAfterSeconds: 0, attempts: 0);
    }

    public function recordFailure(string $scope, string $identifier): RateLimitDecision
    {
        $this->failures[] = ['scope' => $scope, 'identifier' => $identifier];

        return new RateLimitDecision(allowed: true, retryAfterSeconds: 0, attempts: 1);
    }

    public function recordSuccess(string $scope, string $identifier): void
    {
        $this->successes[] = ['scope' => $scope, 'identifier' => $identifier];
    }

    public function clearBucket(string $scope, string $key): void
    {
        $this->clearedBuckets[] = ['scope' => $scope, 'key' => $key];
    }

    public function purgeExpired(DateTimeImmutable $now): int
    {
        return 0;
    }
}
