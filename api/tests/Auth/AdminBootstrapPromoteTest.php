<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth;

use App\Auth\AdminBootstrapException;
use App\Auth\SecurityEventType;
use DateTimeImmutable;

final class AdminBootstrapPromoteTest extends AdminBootstrapServiceTestCase
{
    public function testPromoteVerifiedAccountGrantsAdminAndReturnsId(): void
    {
        $before = time();
        $accountId = $this->service->promoteByUsername('alice', '  first-operator  ');
        $after = time();

        self::assertSame(11, $accountId);
        self::assertTrue($this->admins->isAdmin(11));

        $record = $this->admins->recordFor(11);
        self::assertNotNull($record);
        self::assertSame('first-operator', $record->grantedBy);
        self::assertGreaterThanOrEqual($before, $record->grantedAt->getTimestamp());
        self::assertLessThanOrEqual($after, $record->grantedAt->getTimestamp());
    }

    public function testPromoteCapsGrantedByAt64Characters(): void
    {
        $this->service->promoteByUsername('ALICE', str_repeat('o', 100));

        $record = $this->admins->recordFor(11);
        self::assertNotNull($record);
        self::assertSame(str_repeat('o', 64), $record->grantedBy);
    }

    public function testPromoteCapsGrantedByAt64CharactersNotBytes(): void
    {
        $this->service->promoteByUsername('ALICE', str_repeat('é', 100));

        $record = $this->admins->recordFor(11);
        self::assertNotNull($record);
        self::assertSame(str_repeat('é', 64), $record->grantedBy);
    }

    public function testPromoteWithBlankGrantedByStoresNull(): void
    {
        $this->service->promoteByUsername('DAVE', '   ');

        $record = $this->admins->recordFor(14);
        self::assertNotNull($record);
        self::assertNull($record->grantedBy);
    }

    public function testPromoteRefusesUnverifiedEmail(): void
    {
        $this->expectException(AdminBootstrapException::class);
        $this->expectExceptionMessageIs('Account email is not verified.');

        try {
            $this->service->promoteByUsername('bob', 'operator');
        } finally {
            self::assertFalse($this->admins->isAdmin(12));
        }
    }

    public function testPromoteRefusesMissingCmsRow(): void
    {
        $this->expectException(AdminBootstrapException::class);
        $this->expectExceptionMessageIs('Account email is not verified.');

        try {
            $this->service->promoteByUsername('CAROL', 'operator');
        } finally {
            self::assertFalse($this->admins->isAdmin(13));
        }
    }

    public function testPromoteRefusesUnknownAccount(): void
    {
        $this->expectException(AdminBootstrapException::class);
        $this->expectExceptionMessageIs('Account not found.');

        $this->service->promoteByUsername('NOBODY', 'operator');
    }

    public function testPromoteAlreadyAdminIsIdempotentAndPreservesOriginalGrant(): void
    {
        $grantedAt = new DateTimeImmutable('2026-06-01T10:00:00+00:00');
        $this->admins->grant(11, 'first-operator', $grantedAt);

        $accountId = $this->service->promoteByUsername('alice', 'second-operator');

        self::assertSame(11, $accountId);
        $record = $this->admins->recordFor(11);
        self::assertNotNull($record);
        self::assertSame('first-operator', $record->grantedBy);
        self::assertSame(
            $grantedAt->getTimestamp(),
            $record->grantedAt->getTimestamp(),
        );
    }

    public function testPromoteRecordsAdminGrantedEventOnce(): void
    {
        $this->service->promoteByUsername('alice', 'operator');

        self::assertSame(1, $this->securityEvents->count());
        self::assertSame(SecurityEventType::AdminGranted, $this->securityEvents->recorded[0]['type']);
        self::assertSame(11, $this->securityEvents->recorded[0]['accountId']);
        self::assertSame('cli', $this->securityEvents->recorded[0]['authMethod']);

        $this->service->promoteByUsername('alice', 'operator');

        self::assertCount(1, $this->securityEvents->recorded, 'Idempotent re-promotion must not record again.');
    }
}
