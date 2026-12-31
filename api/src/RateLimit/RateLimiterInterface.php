<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\RateLimit;

use DateTimeImmutable;

/**
 * check() first, then recordFailure() or recordSuccess(). Only a
 * SHA-256 of the identifier is stored, which is still personal
 * data. Erasure deletes account-linked buckets; IP-only buckets
 * expire normally.
 */
interface RateLimiterInterface
{
    public function check(string $scope, string $identifier): RateLimitDecision;

    public function recordFailure(string $scope, string $identifier): RateLimitDecision;

    public function recordSuccess(string $scope, string $identifier): void;

    /**
     * Delete the bucket for one raw identifier in one scope,
     * hashing the identifier exactly as the other methods do.
     * Clearing a bucket that does not exist is a no-op. This is
     * the administrative reset; recordSuccess() stays the
     * attempt-driven delete.
     */
    public function clearBucket(string $scope, string $key): void;

    /**
     * Delete every bucket whose window has expired at $now and
     * return the number of buckets deleted. A bucket is expired
     * when window_start plus its scope window is at or before $now.
     */
    public function purgeExpired(DateTimeImmutable $now): int;
}
