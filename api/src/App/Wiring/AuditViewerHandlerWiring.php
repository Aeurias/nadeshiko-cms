<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use App\App\Http\AuditViewerHandler;
use App\App\Http\AuthPageRenderer;
use App\App\Http\ProfileSessionResolver;
use App\Auth\AdminAccountRepositoryInterface;
use App\Auth\SecurityEventRepositoryInterface;
use App\Tool\ToolAuditRepositoryInterface;

final readonly class AuditViewerHandlerWiring
{
    public function __construct(
        private ProfileSessionResolver $profileResolver,
        private AdminAccountRepositoryInterface $admins,
        private SecurityEventRepositoryInterface $securityEvents,
        private ToolAuditRepositoryInterface $toolAudit,
        private AuthPageRenderer $pages,
    ) {
    }

    public function handler(): AuditViewerHandler
    {
        return new AuditViewerHandler(
            $this->profileResolver,
            $this->admins,
            $this->securityEvents,
            $this->toolAudit,
            $this->pages,
        );
    }
}
