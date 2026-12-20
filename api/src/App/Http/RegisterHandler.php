<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Auth\AccountRepositoryInterface;
use App\Auth\CmsAccountRepositoryInterface;
use App\Auth\PasswordPolicy;
use App\Auth\SecurityEventRepositoryInterface;
use App\Auth\TokenRepositoryInterface;
use App\Auth\TokenService;
use App\Mail\AuthMailComposer;
use App\Mail\EmailTokenLinkFactory;
use App\Mail\MailerInterface;
use App\Mail\NullMailer;
use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Registration page and registration submission.
 *
 * The handler exposes the route entry points and delegates each flow:
 * RegistrationFlow creates the account and issues verification mail,
 * EmailVerificationFlow peeks at and consumes verification tokens.
 * CSRF and Turnstile ordering, rate limits and the stored-email-only
 * mail rules live in those flows.
 */
final class RegisterHandler
{
    private readonly RegistrationFlow $registration;

    private readonly EmailVerificationFlow $verification;

    /**
     * @param null|Closure(string, string, string): int $createAccount
     * @param null|Closure(string): ?string $storedEmailLookup
     */
    public function __construct(
        AccountRepositoryInterface $accounts,
        PasswordPolicy $passwordPolicy,
        TokenService $tokens,
        ?TokenRepositoryInterface $tokenRepository,
        ?Closure $createAccount,
        HttpSupport $http,
        private readonly AuthPageRenderer $pages,
        ?MailerInterface $mailer = null,
        ?EmailTokenLinkFactory $emailLinks = null,
        ?Closure $storedEmailLookup = null,
        ?SecurityEventRepositoryInterface $securityEvents = null,
        ?CmsAccountRepositoryInterface $cmsAccounts = null,
        ?AuthMailComposer $authMail = null,
        /** @var null|Closure(): bool */
        ?Closure $registrationEnabled = null,
    ) {
        $resolvedMailer = $mailer ?? new NullMailer();
        $resolvedEmailLinks = $emailLinks ?? new EmailTokenLinkFactory('https://wow.example.com');
        $storedEmails = new StoredEmailResolver($storedEmailLookup);

        $this->registration = new RegistrationFlow(
            $accounts,
            $passwordPolicy,
            $tokens,
            $tokenRepository,
            $createAccount,
            $http,
            $resolvedMailer,
            $resolvedEmailLinks,
            $storedEmails,
            $cmsAccounts,
            $pages,
            $authMail,
            $registrationEnabled,
        );
        $this->verification = new EmailVerificationFlow(
            $accounts,
            $tokens,
            $tokenRepository,
            $http,
            $pages,
            $resolvedMailer,
            $storedEmails,
            new AuthSecurityEventRecorder($securityEvents),
            $cmsAccounts,
        );
    }

    public function registerPage(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->pages->renderAuthPage($request, $response, 'auth/register.twig', []);
    }

    public function register(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->registration->register($request, $response);
    }

    public function verifyEmailPage(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->verification->verifyEmailPage($request, $response);
    }

    public function verifyEmail(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->verification->verifyEmail($request, $response);
    }
}
