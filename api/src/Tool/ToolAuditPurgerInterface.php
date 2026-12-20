<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tool;

use DateTimeImmutable;

/**
 * Retention purge for the tool_audit table.
 *
 * Kept separate from ToolAuditRepositoryInterface so that readers
 * and writers of the audit trail do not depend on deletion.
 */
interface ToolAuditPurgerInterface
{
    /**
     * Delete audit rows created strictly before $cutoff.
     *
     * Returns the number of rows deleted.
     */
    public function purgeBefore(DateTimeImmutable $cutoff): int;
}
