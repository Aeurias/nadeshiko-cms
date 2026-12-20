<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Status;

/**
 * TCP reachability probe for a realm port.
 *
 * Implementations answer whether a TCP connection to the given host
 * and port succeeds within the timeout. They should return false on
 * any failure rather than throw, so a status caller can always build
 * a payload. The host and port are internal configuration only: they
 * must never be copied into a public payload by callers.
 */
interface ProberInterface
{
    public function isReachable(string $host, int $port, float $timeoutSeconds): bool;
}
