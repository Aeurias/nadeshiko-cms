<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use App\Announcements\AnnouncementRepositoryInterface;
use App\App\Http\AnnouncementsHandler;
use App\App\Http\AuthPageRenderer;
use App\App\Http\HttpSupport;
use App\App\Http\ProfileSessionResolver;
use App\Auth\AdminAccountRepositoryInterface;
use App\Auth\AccountRepositoryInterface;

final readonly class AnnouncementsHandlerWiring
{
    public function __construct(
        private ProfileSessionResolver $profileResolver,
        private AdminAccountRepositoryInterface $admins,
        private AnnouncementRepositoryInterface $announcements,
        private HttpSupport $http,
        private AuthPageRenderer $pages,
        private ?AccountRepositoryInterface $accounts = null,
    ) {
    }

    public function handler(): AnnouncementsHandler
    {
        return new AnnouncementsHandler(
            $this->profileResolver,
            $this->admins,
            $this->announcements,
            $this->http,
            $this->pages,
            $this->accounts,
        );
    }
}
