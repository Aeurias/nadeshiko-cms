<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth;

use App\Auth\SecurityEventRecord;
use App\Auth\SecurityEventType;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class SecurityEventRecordTest extends TestCase
{
    public function testInvalidUtf8UserAgentBecomesNull(): void
    {
        $record = new SecurityEventRecord(
            id: 1,
            accountId: 42,
            canonicalUsername: 'PLAYERONE',
            eventType: SecurityEventType::LoginSuccess,
            authMethod: 'password',
            ipAddress: '127.0.0.1',
            userAgent: "bad\xFF\xFE agent",
            createdAt: new DateTimeImmutable('now'),
        );

        self::assertNull($record->userAgent);
    }

    public function testMultibyteUserAgentTruncatesByCodePoints(): void
    {
        $userAgent = str_repeat('a', 254) . 'é' . str_repeat('b', 10);
        $record = new SecurityEventRecord(
            id: 1,
            accountId: 42,
            canonicalUsername: 'PLAYERONE',
            eventType: SecurityEventType::LoginSuccess,
            authMethod: 'password',
            ipAddress: '127.0.0.1',
            userAgent: $userAgent,
            createdAt: new DateTimeImmutable('now'),
        );

        self::assertSame(255, mb_strlen((string) $record->userAgent, 'UTF-8'));
        self::assertTrue(mb_check_encoding((string) $record->userAgent, 'UTF-8'));
        self::assertStringEndsWith('é', (string) $record->userAgent);
    }
}
