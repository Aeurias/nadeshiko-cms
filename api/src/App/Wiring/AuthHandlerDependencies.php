<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use App\Auth\CmsAccountRepositoryInterface;
use App\Auth\SecurityEventRepositoryInterface;
use App\Auth\TokenRepositoryInterface;
use App\Auth\WebsiteBanRepositoryInterface;
use App\Mail\AuthMailComposer;
use App\Mail\EmailTokenLinkFactory;
use App\Mail\MailerInterface;
use App\RateLimit\RateLimiterInterface;
use App\Session\CsrfService;
use Closure;

/**
 * Optional dependencies for AuthHandlers.
 *
 * Every field defaults to the same fallback the constructor used
 * before this object existed, so an empty instance keeps the old
 * fail-closed behaviour.
 */
final readonly class AuthHandlerDependencies
{
    /**
     * @param null|Closure(string, string, string): int $createAccount
     * @param null|Closure(string, array<string, mixed>): string $pageRenderer
     * @param null|Closure(string): ?string $storedEmailLookup
     * @param null|Closure(): list<string> $oauthProvidersProvider
     * @param null|Closure(): list<string> $trustedProxiesProvider
     */
    public function __construct(
        public ?TokenRepositoryInterface $tokenRepository = null,
        public ?Closure $createAccount = null,
        public ?Closure $pageRenderer = null,
        public ?CsrfService $csrfService = null,
        public ?MailerInterface $mailer = null,
        public ?EmailTokenLinkFactory $emailLinks = null,
        public ?RateLimiterInterface $rateLimiter = null,
        public ?Closure $storedEmailLookup = null,
        public ?SecurityEventRepositoryInterface $securityEvents = null,
        public ?CmsAccountRepositoryInterface $cmsAccounts = null,
        public ?Closure $oauthProvidersProvider = null,
        public ?Closure $trustedProxiesProvider = null,
        public ?WebsiteBanRepositoryInterface $websiteBans = null,
        public ?AuthMailComposer $authMail = null,
        /** @var null|Closure(): bool */
        public ?Closure $registrationEnabled = null,
        /** @var null|Closure(): string */
        public ?Closure $turnstileSiteKeyProvider = null,
    ) {
    }
}
