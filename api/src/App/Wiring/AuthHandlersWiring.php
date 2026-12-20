<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use App\App\Http\AuthHandlers;
use App\Auth\AccountRepositoryInterface;
use App\Auth\CmsAccountRepositoryInterface;
use App\Auth\PasswordPolicy;
use App\Auth\SecurityEventRepositoryInterface;
use App\Auth\TokenRepositoryInterface;
use App\Auth\TokenService;
use App\Auth\TurnstileVerifierInterface;
use App\Auth\WebsiteBanRepositoryInterface;
use App\Mail\AuthMailComposer;
use App\Mail\EmailTokenLinkFactory;
use App\Mail\MailerInterface;
use App\RateLimit\RateLimiterInterface;
use App\Session\CsrfService;
use App\Session\SessionService;
use Closure;

final class AuthHandlersWiring
{
    /**
     * @param null|Closure(string): ?string $storedEmailLookup
     * @param null|Closure(): list<string> $oauthProvidersProvider
     * @param null|Closure(): list<string> $trustedProxiesProvider
     */
    public static function create(
        AccountRepositoryInterface $accounts,
        SessionService $sessions,
        TurnstileVerifierInterface $turnstile,
        PasswordPolicy $passwordPolicy,
        TokenService $tokens,
        ?TokenRepositoryInterface $tokenRepository,
        CsrfService $csrf,
        MailerInterface $mailer,
        EmailTokenLinkFactory $emailLinks,
        RateLimiterInterface $rateLimiter,
        ?Closure $storedEmailLookup,
        ?SecurityEventRepositoryInterface $securityEvents,
        ?CmsAccountRepositoryInterface $cmsAccounts,
        ?Closure $oauthProvidersProvider,
        ?Closure $trustedProxiesProvider,
        ?WebsiteBanRepositoryInterface $websiteBans,
        ?AuthMailComposer $authMail = null,
        ?Closure $registrationEnabled = null,
        /** @var null|Closure(): string */
        ?Closure $turnstileSiteKeyProvider = null,
    ): AuthHandlers {
        return new AuthHandlers(
            $accounts,
            $sessions,
            $turnstile,
            $passwordPolicy,
            $tokens,
            new AuthHandlerDependencies(
                tokenRepository: $tokenRepository,
                createAccount: static fn (string $username, string $salt, string $verifier): int => $accounts->createAccount(
                    $username,
                    $salt,
                    $verifier,
                ),
                csrfService: $csrf,
                mailer: $mailer,
                emailLinks: $emailLinks,
                rateLimiter: $rateLimiter,
                storedEmailLookup: $storedEmailLookup,
                securityEvents: $securityEvents,
                cmsAccounts: $cmsAccounts,
                oauthProvidersProvider: $oauthProvidersProvider,
                trustedProxiesProvider: $trustedProxiesProvider,
                websiteBans: $websiteBans,
                authMail: $authMail,
                registrationEnabled: $registrationEnabled,
                turnstileSiteKeyProvider: $turnstileSiteKeyProvider,
            ),
        );
    }
}
