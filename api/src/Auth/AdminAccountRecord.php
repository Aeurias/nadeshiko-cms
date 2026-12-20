<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * One stored admin_accounts row, as read from wow_cms.
 *
 * accountId is a plain copy of the game account id in acore_auth;
 * there is no cross-database foreign key. grantedBy is the
 * operator who granted the role, or null when no operator was
 * recorded. grantedAt is the original UTC grant time: a repeated
 * grant never moves it.
 */
final readonly class AdminAccountRecord
{
    public function __construct(
        public int $accountId,
        public ?string $grantedBy,
        public DateTimeImmutable $grantedAt,
    ) {
        if ($this->accountId < 1) {
            throw new InvalidArgumentException('Admin account id must be positive.');
        }
    }
}
