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
use App\App\Http\OAuthHandler;
use App\App\Http\SteamAuthHandler;
use App\Auth\AccountRepositoryInterface;
use App\Auth\CmsAccountRepositoryInterface;
use App\Auth\OAuth\OAuthIdentityRepositoryInterface;
use App\Auth\OAuth\OAuthProviderInterface;
use App\Auth\OAuth\OAuthStateService;
use App\Auth\OAuth\SteamOpenIdProvider;
use App\Auth\SecurityEventRepositoryInterface;
use App\Auth\WebsiteBanRepositoryInterface;
use App\RateLimit\RateLimiterInterface;
use App\Session\CsrfService;
use App\Session\SessionService;
use Closure;
use DateTimeImmutable;

final readonly class OAuthHandlerWiring
{
    /**
     * @param array<string, OAuthProviderInterface> $providers
     * @param Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private array $providers,
        private OAuthStateService $states,
        private OAuthIdentityRepositoryInterface $identities,
        private AccountRepositoryInterface $accounts,
        private SessionService $sessions,
        private CsrfService $csrf,
        private AuthPageRenderer $pages,
        private ?SecurityEventRepositoryInterface $securityEvents,
        private ?CmsAccountRepositoryInterface $cmsAccounts,
        private ?HttpSupport $http,
        private Closure $clock,
        private ?RateLimiterInterface $rateLimiter,
        private ?WebsiteBanRepositoryInterface $websiteBans = null,
    ) {
    }

    public function handler(): OAuthHandler
    {
        return new OAuthHandler(
            $this->providers,
            $this->states,
            $this->identities,
            $this->accounts,
            $this->sessions,
            $this->csrf,
            $this->pages,
            $this->securityEvents,
            $this->cmsAccounts,
            $this->http,
            clock: $this->clock,
            rateLimiter: $this->rateLimiter,
            websiteBans: $this->websiteBans,
        );
    }

    public function steam(SteamOpenIdProvider $steam): SteamAuthHandler
    {
        return new SteamAuthHandler(
            $steam,
            $this->states,
            $this->identities,
            $this->sessions,
            $this->pages,
            $this->securityEvents,
            $this->cmsAccounts,
            $this->http,
            $this->clock,
            $this->websiteBans,
        );
    }
}
