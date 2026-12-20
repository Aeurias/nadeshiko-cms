<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Session;

use DateInterval;
use DateTimeImmutable;

/**
 * Idle and absolute expiry arithmetic for server-side sessions.
 *
 * Sliding renewal moves the idle expiry but never past the absolute
 * one, so activity cannot extend a session's maximum life.
 */
final class SessionExpiry
{
    public function __construct(
        private readonly int $idleTimeoutSeconds,
        private readonly int $absoluteTimeoutSeconds,
    ) {
    }

    public function idleTimeoutSeconds(): int
    {
        return $this->idleTimeoutSeconds;
    }

    public function absoluteTimeoutSeconds(): int
    {
        return $this->absoluteTimeoutSeconds;
    }

    public function idleExpiry(
        DateTimeImmutable $now,
        DateTimeImmutable $absoluteExpiresAt,
    ): DateTimeImmutable {
        $candidate = $this->addSeconds($now, $this->idleTimeoutSeconds);

        return $candidate > $absoluteExpiresAt ? $absoluteExpiresAt : $candidate;
    }

    public function addSeconds(DateTimeImmutable $from, int $seconds): DateTimeImmutable
    {
        return $from->add(new DateInterval('PT' . $seconds . 'S'));
    }
}
