<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Tool;

use App\Tool\ToolAuditRecord;
use App\Tool\ToolAuditRepositoryInterface;
use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;

/**
 * In-memory audit repository. Set $throwOnRecord to prove the
 * gateway keeps audit writes best-effort.
 */
final class FakeAuditRepository implements ToolAuditRepositoryInterface
{
    /** @var list<ToolAuditRecord> */
    public array $records = [];

    public bool $throwOnRecord = false;

    private int $nextId = 1;

    public function record(
        int $actorAccountId,
        string $tool,
        ?string $characterName,
        ?int $itemId,
        bool $success,
        ?string $errorClass,
        DateTimeImmutable $createdAt,
    ): int {
        if ($this->throwOnRecord) {
            throw new RuntimeException('audit write failed');
        }

        $record = new ToolAuditRecord(
            id: $this->nextId,
            actorAccountId: $actorAccountId,
            tool: $tool,
            characterName: $characterName,
            itemId: $itemId,
            success: $success,
            errorClass: $errorClass,
            createdAt: $createdAt,
        );
        $this->records[] = $record;
        $this->nextId++;

        return $record->id;
    }

    public function anonymizeForActor(int $actorId): int
    {
        return 0;
    }

    public function listForActor(int $actorId, int $limit = 50): array
    {
        if ($limit < 1 || $limit > 200) {
            throw new InvalidArgumentException('Tool audit listing limit must be between 1 and 200.');
        }

        $own = [];
        foreach (array_reverse($this->records) as $record) {
            if ($record->actorAccountId === $actorId) {
                $own[] = $record;
            }
        }

        return array_slice($own, 0, $limit);
    }
}
