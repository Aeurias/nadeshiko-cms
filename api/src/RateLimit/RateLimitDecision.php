<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\RateLimit;

use InvalidArgumentException;

/**
 * Outcome of a rate limit check for one bucket.
 *
 * Invariant: allowed is true exactly when retryAfterSeconds is 0.
 * There is no hard lockout in this design: a bucket that has passed
 * the free attempts reports the delay the caller should observe
 * before the next attempt, and attempts keeps counting up to the
 * delay cap for as long as the window lasts.
 */
final readonly class RateLimitDecision
{
    public function __construct(
        public bool $allowed,
        public int $retryAfterSeconds,
        public int $attempts,
    ) {
        if ($this->attempts < 0) {
            throw new InvalidArgumentException('Rate limit attempts must not be negative.');
        }

        if ($this->retryAfterSeconds < 0) {
            throw new InvalidArgumentException('Rate limit retry delay must not be negative.');
        }

        if ($this->allowed && $this->retryAfterSeconds !== 0) {
            throw new InvalidArgumentException('An allowed rate limit decision must have a zero retry delay.');
        }

        if (!$this->allowed && $this->retryAfterSeconds === 0) {
            throw new InvalidArgumentException('A blocked rate limit decision must have a positive retry delay.');
        }
    }
}
