<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Leaderboard;

/**
 * Staff account lookup for leaderboard exclusion.
 *
 * The owner decision is to keep staff accounts (game master level
 * above zero) off every leaderboard while still counting them
 * online. Every character on a staff account is excluded, not just
 * one character, because exclusion is by account id. Implementations
 * read acore_auth only; the builder drops their characters in PHP,
 * so there is no cross-database join.
 */
interface StaffAccountRepositoryInterface
{
    /**
     * Every account id with a game master level above zero,
     * ordered by account id. Implementations guard the result
     * with a hard row cap.
     *
     * @return list<int>
     */
    public function staffAccountIds(): array;
}
