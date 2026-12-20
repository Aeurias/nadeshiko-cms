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
use App\App\Http\ProfileCharactersHandler;
use App\App\Http\ProfileSessionResolver;
use App\App\Http\ProfileSessionsHandler;
use App\App\Http\ProfileSignInMethodsHandler;
use App\App\Http\ProfileStepUpHandler;
use App\App\Http\SecurityActivityHandler;
use App\Auth\AccountRepositoryInterface;
use App\Auth\AdminAccountRepositoryInterface;
use App\Auth\OAuth\OAuthIdentityRepositoryInterface;
use App\Auth\SecurityEventRepositoryInterface;
use App\Characters\BotExclusionService;
use App\Characters\CharacterRepositoryInterface;
use App\Session\SessionRepositoryInterface;
use App\Session\SessionService;
use Closure;

final readonly class ProfileHandlerWiring
{
    public function __construct(
        private SessionService $sessions,
        private SessionRepositoryInterface $sessionRepository,
        private HttpSupport $http,
        private AuthPageRenderer $pages,
        private AccountRepositoryInterface $accounts,
        private SecurityEventRepositoryInterface $securityEvents,
        private ProfileSessionResolver $profileResolver,
        private ?AdminAccountRepositoryInterface $adminAccounts = null,
    ) {
    }

    public function sessions(): ProfileSessionsHandler
    {
        return new ProfileSessionsHandler(
            $this->sessions,
            $this->sessionRepository,
            $this->http,
            $this->pages,
            $this->profileResolver,
            $this->accounts,
            $this->adminAccounts,
        );
    }

    public function characters(
        ?CharacterRepositoryInterface $characters,
        ?BotExclusionService $bots,
    ): ?ProfileCharactersHandler {
        if ($characters === null) {
            return null;
        }

        return new ProfileCharactersHandler(
            $this->profileResolver,
            $characters,
            $bots,
            $this->pages,
        );
    }

    public function securityActivity(): SecurityActivityHandler
    {
        return new SecurityActivityHandler(
            $this->profileResolver,
            $this->securityEvents,
            $this->pages,
        );
    }

    public function stepUp(): ProfileStepUpHandler
    {
        return new ProfileStepUpHandler(
            $this->profileResolver,
            $this->sessions,
            $this->http,
            $this->pages,
            $this->accounts,
            $this->securityEvents,
        );
    }

    /**
     * @param Closure(): list<string> $enabledProvidersProvider
     */
    public function signInMethods(
        OAuthIdentityRepositoryInterface $identities,
        Closure $enabledProvidersProvider,
    ): ProfileSignInMethodsHandler {
        return new ProfileSignInMethodsHandler(
            $this->profileResolver,
            $identities,
            $this->pages,
            $enabledProvidersProvider,
        );
    }
}
