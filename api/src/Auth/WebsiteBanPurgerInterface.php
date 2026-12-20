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
 * Retention purge for expired rows in website_bans.
 *
 * Kept separate from WebsiteBanRepositoryInterface so that the
 * ban gates do not depend on deletion.
 */
interface WebsiteBanPurgerInterface
{
    /**
     * Delete ban rows whose expiry is strictly before $cutoff.
     *
     * Permanent bans (null expiry) are never deleted. Returns the
     * number of rows deleted.
     */
    public function purgeExpiredBefore(DateTimeImmutable $cutoff): int;
}
