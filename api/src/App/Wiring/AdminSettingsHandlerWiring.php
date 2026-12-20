<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use App\App\Http\AdminSettingsHandler;
use App\App\Http\AuthPageRenderer;
use App\App\Http\HttpSupport;
use App\App\Http\ProfileSessionResolver;
use App\Auth\AccountRepositoryInterface;
use App\Auth\AdminAccountRepositoryInterface;
use App\Mail\MailerInterface;
use App\Settings\SiteSettingsService;
use Closure;

final readonly class AdminSettingsHandlerWiring
{
    /**
     * @param null|Closure(string): ?string $storedEmailLookup
     */
    public function __construct(
        private ProfileSessionResolver $profileResolver,
        private AdminAccountRepositoryInterface $admins,
        private SiteSettingsService $settings,
        private HttpSupport $http,
        private AuthPageRenderer $pages,
        private ?MailerInterface $mailer,
        private ?AccountRepositoryInterface $accounts,
        private ?Closure $storedEmailLookup,
    ) {
    }

    public function handler(): AdminSettingsHandler
    {
        return new AdminSettingsHandler(
            $this->profileResolver,
            $this->admins,
            $this->settings,
            $this->http,
            $this->pages,
            $this->mailer,
            $this->accounts,
            $this->storedEmailLookup,
        );
    }
}
