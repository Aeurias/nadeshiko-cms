<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Leaderboard;

use App\Leaderboard\StaffAccountRepositoryInterface;
use Throwable;

/**
 * In-memory staff account set for leaderboard tests, with an
 * optional failure so the fail-soft path can be proven.
 */
final class FakeStaffAccountRepository implements StaffAccountRepositoryInterface
{
    /**
     * @var list<int>
     */
    public array $ids = [];

    public ?Throwable $failure = null;

    /**
     * @return list<int>
     */
    public function staffAccountIds(): array
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        $ids = $this->ids;
        sort($ids);

        return $ids;
    }
}
