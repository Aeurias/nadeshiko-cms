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

final class AdminBootstrapDemoteTest extends AdminBootstrapServiceTestCase
{
    public function testDemoteRecordsAdminRevokedEvent(): void
    {
        $this->service->promoteByUsername('alice', 'operator');
        $this->service->promoteByUsername('dave', 'operator');

        $this->service->demoteByUsername('alice');

        self::assertSame(3, $this->securityEvents->count());
        self::assertSame(SecurityEventType::AdminRevoked, $this->securityEvents->recorded[2]['type']);
    }

    public function testDemoteLastAdminIsRefused(): void
    {
        $this->admins->grant(11, 'operator', new DateTimeImmutable('2026-06-01T10:00:00+00:00'));

        $this->expectException(AdminBootstrapException::class);
        $this->expectExceptionMessageIs('Cannot remove the last admin.');

        try {
            $this->service->demoteByUsername('alice');
        } finally {
            self::assertTrue($this->admins->isAdmin(11));
        }
    }

    public function testDemoteNonLastAdminRevokes(): void
    {
        $grantedAt = new DateTimeImmutable('2026-06-01T10:00:00+00:00');
        $this->admins->grant(11, 'operator', $grantedAt);
        $this->admins->grant(14, 'operator', $grantedAt);

        $this->service->demoteByUsername('alice');

        self::assertFalse($this->admins->isAdmin(11));
        self::assertTrue($this->admins->isAdmin(14));
    }

    public function testDemoteUnknownAccountIsRefused(): void
    {
        $this->expectException(AdminBootstrapException::class);
        $this->expectExceptionMessageIs('Account not found.');

        $this->service->demoteByUsername('NOBODY');
    }
}
