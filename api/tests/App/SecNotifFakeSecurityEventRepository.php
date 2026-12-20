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
use DateTimeImmutable;

/**
 * Security events with working per-account history, so tests can
 * seed recognised networks before driving a login.
 */
final class SecNotifFakeSecurityEventRepository implements SecurityEventRepositoryInterface
{
    /** @var list<SecurityEventRecord> */
    public array $events = [];

    private int $nextId = 1;

    public function __construct(
        private readonly DateTimeImmutable $now,
    ) {
    }

    public function seedPrevious(int $accountId, SecurityEventType $type, ?string $ipAddress): void
    {
        $this->events[] = new SecurityEventRecord(
            $this->nextId++,
            $accountId,
            'HERO',
            $type,
            'password',
            $ipAddress,
            'TestBrowser/1.0',
            $this->now,
        );
    }

    public function record(
        ?int $accountId,
        ?string $canonicalUsername,
        SecurityEventType $type,
        ?string $authMethod,
        ?string $ipAddress,
        ?string $userAgent,
    ): int {
        $id = $this->nextId++;
        $this->events[] = new SecurityEventRecord(
            $id,
            $accountId,
            $canonicalUsername,
            $type,
            $authMethod,
            $ipAddress,
            $userAgent,
            $this->now,
        );

        return $id;
    }

    /**
     * @return list<SecurityEventRecord>
     */
    public function listForAccount(int $accountId, int $limit = 50, int $offset = 0): array
    {
        $matching = [];
        foreach (array_reverse($this->events) as $event) {
            if ($event->accountId === $accountId) {
                $matching[] = $event;
            }
        }

        return array_slice($matching, $offset, $limit);
    }


    public function listForAccountAfter(
        int $accountId,
        int $limit,
        ?\App\Auth\SecurityEventRecord $cursor = null,
    ): array {
        $matching = array_values(array_filter(
            $this->events,
            static fn (SecurityEventRecord $record): bool => $record->accountId === $accountId,
        ));
        if ($cursor !== null) {
            $matching = array_values(array_filter(
                $matching,
                static fn (SecurityEventRecord $record): bool => $record->createdAt < $cursor->createdAt
                    || ($record->createdAt->getTimestamp() === $cursor->createdAt->getTimestamp() && $record->id < $cursor->id),
            ));
        }
        usort($matching, static fn (SecurityEventRecord $a, SecurityEventRecord $b): int => [$b->createdAt, $b->id] <=> [$a->createdAt, $a->id]);

        return array_slice($matching, 0, $limit);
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
