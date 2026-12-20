<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\RateLimit;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Array-backed rate limiter for tests and default wiring.
 *
 * Non-persistent: counters live only for this process, so this
 * implementation must never guard a real endpoint on its own;
 * PdoRateLimiter over wow_cms is the production implementation.
 * Buckets are keyed by the same scope:SHA256(scope:identifier)
 * value the PDO limiter stores, so the raw identifier is never
 * held in memory either. Hashing is not anonymisation: the
 * identifiers are guessable and hashed buckets must still be
 * treated as personal data.
 */
final class InMemoryRateLimiter implements RateLimiterInterface
{
    private readonly ProgressiveDelayPolicy $policy;

    /**
     * @var array<string, array{windowStart: DateTimeImmutable, attempts: int}>
     */
    private array $buckets = [];

    public function __construct(?ProgressiveDelayPolicy $policy = null)
    {
        $this->policy = $policy ?? new ProgressiveDelayPolicy();
    }

    public function check(string $scope, string $identifier): RateLimitDecision
    {
        $this->assertUsable($scope, $identifier);
        $now = $this->policy->now();
        $bucket = $this->buckets[self::keyFor($scope, $identifier)] ?? null;

        if ($bucket === null) {
            return $this->policy->decisionFor($scope, 0, null, $now);
        }

        return $this->policy->decisionFor($scope, $bucket['attempts'], $bucket['windowStart'], $now);
    }

    public function recordFailure(string $scope, string $identifier): RateLimitDecision
    {
        $this->assertUsable($scope, $identifier);
        $now = $this->policy->now();
        $key = self::keyFor($scope, $identifier);
        $bucket = $this->buckets[$key] ?? null;

        if ($bucket === null || $this->policy->isWindowExpired($scope, $bucket['windowStart'], $now)) {
            $bucket = ['windowStart' => $now, 'attempts' => 1];
        } else {
            $bucket = [
                'windowStart' => $bucket['windowStart'],
                'attempts' => $bucket['attempts'] + 1,
            ];
        }

        $this->buckets[$key] = $bucket;

        return $this->policy->decisionFor($scope, $bucket['attempts'], $bucket['windowStart'], $now);
    }

    public function recordSuccess(string $scope, string $identifier): void
    {
        $this->assertUsable($scope, $identifier);

        unset($this->buckets[self::keyFor($scope, $identifier)]);
    }

    public function clearBucket(string $scope, string $key): void
    {
        $this->assertUsable($scope, $key);

        unset($this->buckets[self::keyFor($scope, $key)]);
    }

    public function purgeExpired(DateTimeImmutable $now): int
    {
        $purged = 0;
        foreach (array_keys($this->buckets) as $key) {
            $scope = substr($key, 0, (int) strpos($key, ':'));
            if ($this->policy->isWindowExpired($scope, $this->buckets[$key]['windowStart'], $now)) {
                unset($this->buckets[$key]);
                $purged++;
            }
        }

        return $purged;
    }

    private function assertUsable(string $scope, string $identifier): void
    {
        $this->policy->windowSecondsForScope($scope);

        if ($identifier === '') {
            throw new InvalidArgumentException('Rate limit identifier must not be empty.');
        }
    }

    private static function keyFor(string $scope, string $identifier): string
    {
        return $scope . ':' . hash('sha256', $scope . ':' . $identifier);
    }
}
