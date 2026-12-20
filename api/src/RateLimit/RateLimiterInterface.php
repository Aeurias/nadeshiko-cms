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
 * Progressive-delay rate limiting over per-IP and per-account buckets.
 *
 * Handler contract: call check() before an attempt and honour a
 * blocked decision (delay or a response carrying the retry delay),
 * call recordFailure() after a rejected attempt, and call
 * recordSuccess() after an accepted attempt to reset that bucket.
 * The identifier is an IP address for the *_ip scopes and the
 * account identifier (username or email, normalised by the caller)
 * for the *_account scopes. Implementations store only a SHA-256
 * hash of the identifier, never the plain form. A hash is not
 * anonymisation: IP addresses and usernames are guessable, so a
 * leaked bucket table can be reversed by enumeration and hashed
 * identifiers must still be treated as personal data.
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
