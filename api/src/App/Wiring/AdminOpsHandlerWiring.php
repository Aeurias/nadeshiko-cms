<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use App\App\Http\AdminOpsHandler;
use App\App\Http\AuthPageRenderer;
use App\App\Http\HttpSupport;
use App\App\Http\ProfileSessionResolver;
use App\Auth\AccountRepositoryInterface;
use App\Auth\AdminAccountRepositoryInterface;
use App\Auth\TokenRepositoryInterface;
use App\Auth\TokenService;
use App\Auth\WebsiteBanRepositoryInterface;
use App\Characters\CharacterRepositoryInterface;
use App\Mail\EmailTokenLinkFactory;
use App\Mail\MailerInterface;
use App\RateLimit\RateLimiterInterface;
use App\Session\SessionRepositoryInterface;
use App\Session\SessionService;
use App\Tool\CharacterDumpTool;
use Closure;

final readonly class AdminOpsHandlerWiring
{
    /**
     * @param null|Closure(string): ?string $storedEmailLookup
     */
    public function __construct(
        private ProfileSessionResolver $profileResolver,
        private AdminAccountRepositoryInterface $admins,
        private WebsiteBanRepositoryInterface $bans,
        private AccountRepositoryInterface $accounts,
        private SessionService $sessions,
        private SessionRepositoryInterface $sessionRepository,
        private HttpSupport $http,
        private TokenService $tokens,
        private ?TokenRepositoryInterface $tokenRepository,
        private MailerInterface $mailer,
        private EmailTokenLinkFactory $emailLinks,
        private ?RateLimiterInterface $rateLimiter,
        private ?CharacterRepositoryInterface $characters,
        private ?CharacterDumpTool $characterDump,
        private ?Closure $storedEmailLookup,
    ) {
    }

    public function handler(): AdminOpsHandler
    {
        return new AdminOpsHandler(
            $this->profileResolver,
            $this->admins,
            $this->bans,
            $this->accounts,
            $this->sessions,
            $this->sessionRepository,
            $this->http,
            $this->tokens,
            $this->tokenRepository,
            $this->mailer,
            $this->emailLinks,
            $this->rateLimiter,
            $this->characters,
            $this->characterDump,
            $this->storedEmailLookup,
        );
    }
}
