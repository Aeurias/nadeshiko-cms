<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth;

use App\Auth\AdminAccountRecord;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AdminAccountRecordTest extends TestCase
{
    public function testAcceptsTheFirstPositiveAccountId(): void
    {
        $record = new AdminAccountRecord(1, null, new DateTimeImmutable('2026-01-01 00:00:00 UTC'));

        self::assertSame(1, $record->accountId);
    }

    public function testRejectsAZeroAccountId(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('Admin account id must be positive.'));

        new AdminAccountRecord(0, null, new DateTimeImmutable('2026-01-01 00:00:00 UTC'));
    }

    public function testRejectsANegativeAccountId(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new AdminAccountRecord(-5, 'operator', new DateTimeImmutable('2026-01-01 00:00:00 UTC'));
    }
}
