<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth\OAuth;

use App\Auth\SecurityEventRecord;
use App\Auth\SecurityEventRepositoryInterface;
use App\Auth\SecurityEventType;
use DateTimeImmutable;
use RuntimeException;

final class FakeSecurityEventRepository implements SecurityEventRepositoryInterface
{
    /**
     * @var list<array{accountId: ?int, canonicalUsername: ?string, type: SecurityEventType, authMethod: ?string, ipAddress: ?string, userAgent: ?string}>
     */
    public array $recorded = [];

    public bool $fail = false;

    public function record(
        ?int $accountId,
        ?string $canonicalUsername,
        SecurityEventType $type,
        ?string $authMethod,
        ?string $ipAddress,
        ?string $userAgent,
    ): int {
        if ($this->fail) {
            throw new RuntimeException('Security event storage unavailable.');
        }

        $this->recorded[] = [
            'accountId' => $accountId,
            'canonicalUsername' => $canonicalUsername,
            'type' => $type,
            'authMethod' => $authMethod,
            'ipAddress' => $ipAddress,
            'userAgent' => $userAgent,
        ];

        return count($this->recorded);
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
        return 0;
    }

    public function purgeExpired(DateTimeImmutable $before): int
    {
        return 0;
    }
}
