<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use App\App\Http\AuthPageRenderer;
use App\App\Http\ClaimHandler;
use App\App\Http\EmailChangeHandler;
use App\App\Http\HttpSupport;
use App\App\Http\PasswordChangeHandler;
use App\Auth\AccountRepositoryInterface;
use App\Auth\CmsAccountRepositoryInterface;
use App\Auth\PasswordPolicy;
use App\Auth\SecurityEventRepositoryInterface;
use App\Auth\TokenRepositoryInterface;
use App\Auth\TokenService;
use App\Auth\WebsiteBanRepositoryInterface;
use App\Mail\AuthMailComposer;
use App\Mail\EmailTokenLinkFactory;
use App\Mail\MailerInterface;
use App\Session\SessionService;
use Closure;

final readonly class AuthFlowHandlerWiring
{
    public function __construct(
        private SessionService $sessions,
        private HttpSupport $http,
        private AuthPageRenderer $pages,
        private CmsAccountRepositoryInterface $cmsAccounts,
        private TokenService $tokens,
        private ?TokenRepositoryInterface $tokenRepository,
        private MailerInterface $mailer,
        private EmailTokenLinkFactory $emailLinks,
        private AccountRepositoryInterface $accounts,
        private PasswordPolicy $passwordPolicy,
        private ?SecurityEventRepositoryInterface $securityEvents,
        private ?WebsiteBanRepositoryInterface $websiteBans = null,
        /** @var null|Closure(string): ?string */
        private ?Closure $storedEmailLookup = null,
        private ?AuthMailComposer $authMail = null,
    ) {
    }

    public function claim(): ClaimHandler
    {
        return new ClaimHandler(
            $this->sessions,
            $this->http,
            $this->pages,
            $this->cmsAccounts,
            $this->tokens,
            $this->tokenRepository,
            $this->mailer,
            $this->emailLinks,
            $this->accounts,
            $this->authMail,
        );
    }

    public function passwordChange(): PasswordChangeHandler
    {
        return new PasswordChangeHandler(
            $this->accounts,
            $this->sessions,
            $this->http,
            $this->pages,
            $this->passwordPolicy,
            $this->securityEvents,
            mailer: $this->mailer,
            storedEmailLookup: $this->storedEmailLookup,
            websiteBans: $this->websiteBans,
        );
    }

    public function emailChange(): EmailChangeHandler
    {
        return new EmailChangeHandler(
            $this->accounts,
            $this->sessions,
            $this->http,
            $this->pages,
            $this->passwordPolicy,
            $this->cmsAccounts,
            $this->tokens,
            $this->tokenRepository,
            $this->mailer,
            $this->emailLinks,
            $this->securityEvents,
            $this->websiteBans,
        );
    }
}
