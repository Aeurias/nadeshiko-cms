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
 * One stored cms_accounts row, as read from wow_cms.
 *
 * accountId is a plain copy of the game account id in acore_auth;
 * there is no cross-database foreign key. emailVerifiedAt is the
 * authority flag for email: until it is set, email is unverified
 * and verifiedEmail (the generated column mirror) stays null, so
 * unverified addresses never reserve the unique key. claimedAt is
 * set by the first verified promotion and is nullable until then.
 * Datetimes are UTC.
 */
final readonly class CmsAccountRecord
{
    public function __construct(
        public int $id,
        public int $accountId,
        public CmsAccountSource $source,
        public ?string $email,
        public ?string $pendingEmail,
        public ?DateTimeImmutable $emailVerifiedAt,
        public ?string $verifiedEmail,
        public DateTimeImmutable $createdAt,
        public ?DateTimeImmutable $claimedAt,
        public ?DateTimeImmutable $lastLoginAt,
        public DateTimeImmutable $updatedAt,
    ) {
        if ($this->id < 1) {
            throw new InvalidArgumentException('CMS account id must be positive.');
        }

        if ($this->accountId < 1) {
            throw new InvalidArgumentException('CMS account account id must be positive.');
        }
    }
}
