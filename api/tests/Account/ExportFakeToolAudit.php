<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Account;

use App\Tool\ToolAuditRecord;
use App\Tool\ToolAuditRepositoryInterface;
use DateTimeImmutable;

final class ExportFakeToolAudit implements ToolAuditRepositoryInterface
{
    /**
     * @var list<ToolAuditRecord>
     */
    public array $records = [];

    public function record(
        int $actorAccountId,
        string $tool,
        ?string $characterName,
        ?int $itemId,
        bool $success,
        ?string $errorClass,
        DateTimeImmutable $createdAt,
    ): int {
        return 1;
    }

    public function listForActor(int $actorId, int $limit = 50): array
    {
        return array_slice(array_values(array_filter(
            $this->records,
            static fn (ToolAuditRecord $record): bool => $record->actorAccountId === $actorId,
        )), 0, $limit);
    }

    public function anonymizeForActor(int $actorId): int
    {
        return 0;
    }
}
