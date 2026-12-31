<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth;

use App\Auth\CmsAccountRecord;
use App\Auth\CmsAccountSource;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CmsAccountRecordTest extends TestCase
{
    public function testSmallestValidIdentifiersAreAccepted(): void
    {
        $record = self::record();

        self::assertSame(1, $record->id);
        self::assertSame(1, $record->accountId);
    }

    public function testZeroIdIsRejected(): void
    {
        try {
            self::record(id: 0);
            self::fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('CMS account id must be positive.', $exception->getMessage());
        }
    }

    public function testZeroAccountIdIsRejected(): void
    {
        try {
            self::record(accountId: 0);
            self::fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('CMS account account id must be positive.', $exception->getMessage());
        }
    }

    private static function record(int $id = 1, int $accountId = 1): CmsAccountRecord
    {
        $now = new DateTimeImmutable('2026-01-01 00:00:00', new DateTimeZone('UTC'));

        return new CmsAccountRecord(
            id: $id,
            accountId: $accountId,
            source: CmsAccountSource::Registration,
            email: 'player@example.com',
            pendingEmail: null,
            emailVerifiedAt: null,
            verifiedEmail: null,
            createdAt: $now,
            claimedAt: null,
            lastLoginAt: null,
            updatedAt: $now,
        );
    }
}
