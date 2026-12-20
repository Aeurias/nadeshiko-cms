<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Account;

use App\Auth\SecurityEventRecord;
use App\Auth\SecurityEventRepositoryInterface;
use App\Auth\SecurityEventType;
use DateTimeImmutable;

final class ExportFakeSecurityEvents implements SecurityEventRepositoryInterface
{
    /**
     * @var list<SecurityEventRecord>
     */
    public array $records = [];

    public function record(
        ?int $accountId,
        ?string $canonicalUsername,
        SecurityEventType $type,
        ?string $authMethod,
        ?string $ipAddress,
        ?string $userAgent,
    ): int {
        $this->records[] = new SecurityEventRecord(
            id: count($this->records) + 1,
            accountId: $accountId,
            canonicalUsername: $canonicalUsername,
            eventType: $type,
            authMethod: $authMethod,
            ipAddress: $ipAddress,
            userAgent: $userAgent,
            createdAt: new DateTimeImmutable('2026-12-16 12:00:00 UTC'),
        );

        return count($this->records);
    }

    public function listForAccount(int $accountId, int $limit = 50, int $offset = 0): array
    {
        $matched = array_values(array_filter(
            $this->records,
            static fn (SecurityEventRecord $record): bool => $record->accountId === $accountId,
        ));

        return array_slice($matched, $offset, $limit);
    }


    public function listForAccountAfter(
        int $accountId,
        int $limit,
        ?\App\Auth\SecurityEventRecord $cursor = null,
    ): array {
        $rows = [];
        foreach ($this->records as $record) {
            if ($record->accountId !== $accountId) {
                continue;
            }
            if ($cursor !== null) {
                $cmp = $record->createdAt <=> $cursor->createdAt;
                if ($cmp > 0 || ($cmp === 0 && $record->id >= $cursor->id)) {
                    continue;
                }
            }
            $rows[] = $record;
        }
        usort($rows, static fn (\App\Auth\SecurityEventRecord $a, \App\Auth\SecurityEventRecord $b): int => [$b->createdAt, $b->id] <=> [$a->createdAt, $a->id]);

        return array_slice($rows, 0, $limit);
    }

    public function purgeExpired(DateTimeImmutable $before): int
    {
        return 0;
    }

    public function anonymizeForAccount(int $accountId): int
    {
        return 0;
    }
}
