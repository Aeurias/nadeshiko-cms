<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Characters;

/**
 * One row of acore_characters.recovery_item: an item the character
 * destroyed or sold while the worldserver keeps recoveries.
 *
 * id is the value `.item restore` takes. itemName is the world
 * database name when that database is reachable, null otherwise.
 */
final readonly class RecoveryItem
{
    public function __construct(
        public int $id,
        public int $itemEntry,
        public int $count,
        public ?\DateTimeImmutable $deletedAt,
        public ?string $itemName,
    ) {
    }
}
