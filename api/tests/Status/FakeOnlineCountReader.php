<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Status;

use App\Status\OnlineCountReaderInterface;
use Throwable;

/**
 * Test reader returning a fixed count, or throwing a fixed failure.
 */
final class FakeOnlineCountReader implements OnlineCountReaderInterface
{
    public int $calls = 0;

    public function __construct(
        private readonly int $count = 0,
        private readonly ?Throwable $failure = null,
    ) {
    }

    public function countOnline(): int
    {
        $this->calls++;

        if ($this->failure !== null) {
            throw $this->failure;
        }

        return $this->count;
    }
}
