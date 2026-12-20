<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use App\Account\DataExportService;
use App\App\Http\ProfileDataExportHandler;
use App\App\Http\ProfileSessionResolver;
use App\Auth\AccountRepositoryInterface;
use App\Auth\CmsAccountRepositoryInterface;
use App\Auth\OAuth\OAuthIdentityRepositoryInterface;
use App\Auth\Passkey\PasskeyCredentialRepositoryInterface;
use App\Auth\SecurityEventRepositoryInterface;
use App\Characters\CharacterRepositoryInterface;
use App\Session\SessionRepositoryInterface;
use App\Tool\ToolAuditRepositoryInterface;

final readonly class DataExportHandlerWiring
{
    public function __construct(
        private ProfileSessionResolver $profileResolver,
        private AccountRepositoryInterface $accounts,
        private CmsAccountRepositoryInterface $cmsAccounts,
        private SessionRepositoryInterface $sessionRepository,
        private SecurityEventRepositoryInterface $securityEvents,
        private OAuthIdentityRepositoryInterface $oauthIdentities,
        private PasskeyCredentialRepositoryInterface $passkeyCredentials,
        private ToolAuditRepositoryInterface $toolAudit,
        private ?CharacterRepositoryInterface $characters,
    ) {
    }

    public function handler(): ProfileDataExportHandler
    {
        return new ProfileDataExportHandler(
            $this->profileResolver,
            new DataExportService(
                $this->accounts,
                $this->cmsAccounts,
                $this->sessionRepository,
                $this->securityEvents,
                $this->oauthIdentities,
                $this->passkeyCredentials,
                $this->toolAudit,
                $this->characters,
            ),
        );
    }
}
