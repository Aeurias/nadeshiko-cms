<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use App\App\Http\AuthPageRenderer;
use App\App\Http\HttpSupport;
use App\App\Http\PasskeyHandler;
use App\Auth\AccountRepositoryInterface;
use App\Auth\CmsAccountRepositoryInterface;
use App\Auth\Passkey\PasskeyChallengeRepositoryInterface;
use App\Auth\Passkey\PasskeyCredentialRepositoryInterface;
use App\Auth\Passkey\PasskeyService;
use App\Auth\SecurityEventRepositoryInterface;
use App\Auth\WebsiteBanRepositoryInterface;
use App\Session\SessionService;
use Closure;
use DateTimeImmutable;

final readonly class PasskeyHandlerWiring
{
    /**
     * @param Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private SessionService $sessions,
        private HttpSupport $http,
        private AuthPageRenderer $pages,
        private PasskeyCredentialRepositoryInterface $credentials,
        private PasskeyChallengeRepositoryInterface $challenges,
        private AccountRepositoryInterface $accounts,
        private ?SecurityEventRepositoryInterface $securityEvents,
        private ?CmsAccountRepositoryInterface $cmsAccounts,
        private Closure $clock,
        private string $relyingPartyId,
        private string $relyingPartyName,
        private string $origin,
        private ?WebsiteBanRepositoryInterface $websiteBans = null,
    ) {
    }

    public function handler(): PasskeyHandler
    {
        return new PasskeyHandler(
            $this->sessions,
            $this->http,
            $this->pages,
            new PasskeyService(
                $this->credentials,
                $this->challenges,
                $this->clock,
                $this->relyingPartyId,
                $this->relyingPartyName,
                $this->origin,
            ),
            $this->credentials,
            $this->accounts,
            $this->securityEvents,
            $this->cmsAccounts,
            $this->clock,
            $this->websiteBans,
        );
    }
}
