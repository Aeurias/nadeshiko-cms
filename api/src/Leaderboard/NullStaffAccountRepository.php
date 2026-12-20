<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Leaderboard;

/**
 * Staff lookup that never finds anyone.
 *
 * The build command uses it when the acore_auth connection cannot
 * be created, so boards still build without staff exclusion
 * instead of failing the whole run.
 */
final class NullStaffAccountRepository implements StaffAccountRepositoryInterface
{
    public function staffAccountIds(): array
    {
        return [];
    }
}
