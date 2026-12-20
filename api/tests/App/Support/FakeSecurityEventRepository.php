<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App\Support;

use App\Auth\SecurityEventRecord;
use App\Auth\SecurityEventRepositoryInterface;
use App\Auth\SecurityEventType;
use DateTimeImmutable;
use RuntimeException;

final class FakeSecurityEventRepository implements SecurityEventRepositoryInterface
{
    /**
     * @var list<array{accountId: ?int, canonicalUsername: ?string, eventType: SecurityEventType, authMethod: ?string, ipAddress: ?string, userAgent: ?string}>
     */
    public array $records = [];

    public bool $throwsOnRecord = false;

    public function record(
        ?int $accountId,
        ?string $canonicalUsername,
        SecurityEventType $type,
        ?string $authMethod,
        ?string $ipAddress,
        ?string $userAgent,
    ): int {
        if ($this->throwsOnRecord) {
            throw new RuntimeException('Fake security event storage failed.');
        }

        $this->records[] = [
            'accountId' => $accountId,
            'canonicalUsername' => $canonicalUsername,
            'eventType' => $type,
            'authMethod' => $authMethod,
            'ipAddress' => $ipAddress,
            'userAgent' => $userAgent,
        ];

        return count($this->records);
    }

    /**
     * @return list<SecurityEventRecord>
     */
    public function listForAccount(int $accountId, int $limit = 50, int $offset = 0): array
    {
        return [];
    }

    public function listForAccountAfter(
        int $accountId,
        int $limit,
        ?SecurityEventRecord $cursor = null,
    ): array {
        return [];
    }

    public function anonymizeForAccount(int $accountId): int
    {
        $count = 0;
        foreach ($this->records as $index => $record) {
            if (($record['accountId'] ?? null) === $accountId) {
                $this->records[$index]['canonicalUsername'] = null;
                $this->records[$index]['ipAddress'] = null;
                $this->records[$index]['userAgent'] = null;
                $count++;
            }
        }

        return $count;
    }

    public function purgeExpired(DateTimeImmutable $before): int
    {
        return 0;
    }
}
