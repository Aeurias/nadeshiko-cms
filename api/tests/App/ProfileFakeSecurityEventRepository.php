<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\Auth\SecurityEventRecord;
use App\Auth\SecurityEventRepositoryInterface;
use App\Auth\SecurityEventType;
use Closure;
use DateTimeImmutable;

/**
 * In-memory security events recording the account id and limit
 * it was asked for, so tests can prove binding to the session.
 */
final class ProfileFakeSecurityEventRepository implements SecurityEventRepositoryInterface
{
    /**
     * @var list<SecurityEventRecord>
     */
    public array $records = [];

    public ?int $lastListAccountId = null;

    public ?int $lastListLimit = null;

    /**
     * @var Closure(): DateTimeImmutable|null
     */
    private ?Closure $clock = null;

    /**
     * @param null|Closure(): DateTimeImmutable $clock
     */
    public function __construct(?Closure $clock = null)
    {
        $this->clock = $clock;
    }

    public function record(
        ?int $accountId,
        ?string $canonicalUsername,
        SecurityEventType $type,
        ?string $authMethod,
        ?string $ipAddress,
        ?string $userAgent,
    ): int {
        $clock = $this->clock;
        $createdAt = $clock !== null ? $clock() : new DateTimeImmutable();
        $id = $this->records === [] ? 1 : max(array_map(
            static fn (SecurityEventRecord $record): int => $record->id,
            $this->records,
        )) + 1;
        $this->records[] = new SecurityEventRecord(
            id: $id,
            accountId: $accountId,
            canonicalUsername: $canonicalUsername,
            eventType: $type,
            authMethod: $authMethod,
            ipAddress: $ipAddress,
            userAgent: $userAgent,
            createdAt: $createdAt,
        );

        return $id;
    }

    /**
     * @return list<SecurityEventRecord>
     */
    public function listForAccount(int $accountId, int $limit = 50, int $offset = 0): array
    {
        $this->lastListAccountId = $accountId;
        $this->lastListLimit = $limit;

        $matching = [];
        foreach ($this->records as $record) {
            if ($record->accountId === $accountId) {
                $matching[] = $record;
            }
        }

        return array_slice($matching, $offset, $limit);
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

    public function anonymizeForAccount(int $accountId): int
    {
        return 0;
    }

    public function purgeExpired(DateTimeImmutable $before): int
    {
        $kept = [];
        $deleted = 0;
        foreach ($this->records as $record) {
            if ($record->createdAt < $before) {
                $deleted++;
            } else {
                $kept[] = $record;
            }
        }
        $this->records = $kept;

        return $deleted;
    }
}
