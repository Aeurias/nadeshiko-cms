<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth;

use DateTimeImmutable;

/**
 * One issued opaque token: the raw value shown to the user once, plus
 * the SHA-256 hash that is stored instead. The raw value must never be
 * stored, logged, or audited; only the hash belongs in the database.
 */
final readonly class IssuedToken
{
    public function __construct(
        public string $rawToken,
        public string $tokenHash,
        public TokenPurpose $purpose,
        public DateTimeImmutable $issuedAt,
        public DateTimeImmutable $expiresAt,
    ) {
    }

    public function isExpiredAt(DateTimeImmutable $now): bool
    {
        return $now >= $this->expiresAt;
    }
}
