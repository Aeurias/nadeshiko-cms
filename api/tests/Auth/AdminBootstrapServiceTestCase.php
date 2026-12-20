<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth;

use App\Auth\AdminBootstrapService;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

abstract class AdminBootstrapServiceTestCase extends TestCase
{
    protected AdminBootstrapFakeAccountRepository $accounts;

    protected AdminBootstrapFakeAdminRepository $admins;

    protected AdminBootstrapFakeSecurityEvents $securityEvents;

    protected AdminBootstrapService $service;

    protected function setUp(): void
    {
        $verifiedAt = new DateTimeImmutable('2026-01-15T09:30:00+00:00');

        $this->accounts = new AdminBootstrapFakeAccountRepository();
        $this->accounts->addAccount(11, 'ALICE');
        $this->accounts->addAccount(12, 'BOB');
        $this->accounts->addAccount(13, 'CAROL');
        $this->accounts->addAccount(14, 'DAVE');

        $cmsAccounts = new AdminBootstrapFakeCmsAccountRepository($verifiedAt);
        $cmsAccounts->addCmsAccount(11, $verifiedAt);
        $cmsAccounts->addCmsAccount(12, null);
        $cmsAccounts->addCmsAccount(14, $verifiedAt);

        $this->admins = new AdminBootstrapFakeAdminRepository();
        $this->securityEvents = new AdminBootstrapFakeSecurityEvents();
        $this->service = new AdminBootstrapService(
            $this->accounts,
            $cmsAccounts,
            $this->admins,
            $this->securityEvents,
        );
    }
}
