<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth;

use DateTimeImmutable;

final class AdminBootstrapListTest extends AdminBootstrapServiceTestCase
{
    public function testListAdminsResolvesUsernames(): void
    {
        $grantedAt = new DateTimeImmutable('2026-06-01T10:00:00+00:00');
        $this->admins->grant(14, 'operator', $grantedAt);
        $this->admins->grant(11, 'operator', $grantedAt);
        $this->admins->grant(99, 'operator', $grantedAt);

        self::assertSame(
            [
                ['accountId' => 11, 'username' => 'ALICE'],
                ['accountId' => 14, 'username' => 'DAVE'],
                ['accountId' => 99, 'username' => null],
            ],
            $this->service->listAdmins(),
        );
    }
}
