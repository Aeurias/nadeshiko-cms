<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Status;

/**
 * Reads the number of characters flagged online.
 *
 * Implementations may throw on a database failure, for example a
 * PDOException. Fail-soft callers such as RealmStatusService catch
 * Throwable from this method and expose a null count instead of
 * failing the whole status payload.
 */
interface OnlineCountReaderInterface
{
    public function countOnline(): int;
}
