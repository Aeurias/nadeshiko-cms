<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use App\App\Http\AuthPageRenderer;
use App\App\Http\ConnectionGuideHandler;
use App\App\Http\HttpSupport;
use App\App\Http\LoginHandler;
use App\App\Http\PasswordResetHandler;
use App\App\Http\RegisterHandler;
use App\Auth\AccountRepositoryInterface;
use App\Auth\PasswordPolicy;
use App\Auth\TokenService;
use App\Auth\TurnstileVerifierInterface;
use App\Mail\EmailTokenLinkFactory;
use App\Mail\NullMailer;
use App\Session\CsrfService;
use App\Session\SessionService;

/**
 * Builds the sub-handler graph behind the AuthHandlers facade.
 *
 * The facade used to assemble this graph in its constructor. Keeping
 * it here separates the public auth entry points from the object
 * graph and gives the defaults one home.
 */
final readonly class AuthHandlerGraph
{
    public function __construct(
        public LoginHandler $login,
        public RegisterHandler $register,
        public PasswordResetHandler $passwordReset,
        public ConnectionGuideHandler $connectionGuide,
    ) {
    }

    public static function build(
        AccountRepositoryInterface $accounts,
        SessionService $sessions,
        TurnstileVerifierInterface $turnstile,
        PasswordPolicy $passwordPolicy,
        TokenService $tokens,
        AuthHandlerDependencies $dependencies,
    ): self {
        $csrf = $dependencies->csrfService ?? new CsrfService(static fn (): string => '');
        $mailer = $dependencies->mailer ?? new NullMailer();
        $emailLinks = $dependencies->emailLinks ?? new EmailTokenLinkFactory(self::appUrlFromEnvironment());
        $rateLimiter = getenv('RATE_LIMIT_ENABLED') === '0' ? null : $dependencies->rateLimiter;
        $http = new HttpSupport($csrf, $sessions, $turnstile, $rateLimiter, $dependencies->trustedProxiesProvider);
        $pages = new AuthPageRenderer($csrf, $dependencies->pageRenderer, $dependencies->turnstileSiteKeyProvider);

        return new self(
            new LoginHandler(
                $accounts,
                $sessions,
                $http,
                $pages,
                $dependencies->securityEvents,
                $dependencies->cmsAccounts,
                $dependencies->oauthProvidersProvider,
                mailer: $mailer,
                storedEmailLookup: $dependencies->storedEmailLookup,
                websiteBans: $dependencies->websiteBans,
            ),
            new RegisterHandler(
                $accounts,
                $passwordPolicy,
                $tokens,
                $dependencies->tokenRepository,
                $dependencies->createAccount,
                $http,
                $pages,
                $mailer,
                $emailLinks,
                $dependencies->storedEmailLookup,
                $dependencies->securityEvents,
                $dependencies->cmsAccounts,
                $dependencies->authMail,
                $dependencies->registrationEnabled,
            ),
            new PasswordResetHandler(
                $accounts,
                $sessions,
                $passwordPolicy,
                $tokens,
                $dependencies->tokenRepository,
                $http,
                $pages,
                $mailer,
                $emailLinks,
                $dependencies->storedEmailLookup,
                $dependencies->securityEvents,
                $dependencies->authMail,
            ),
            new ConnectionGuideHandler($pages),
        );
    }

    private static function appUrlFromEnvironment(): string
    {
        $appUrl = getenv('APP_URL');

        return is_string($appUrl) && trim($appUrl) !== '' ? $appUrl : 'https://wow.example.com';
    }
}
