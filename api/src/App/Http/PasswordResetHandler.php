<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Auth\AccountRepositoryInterface;
use App\Auth\PasswordPolicy;
use App\Auth\SecurityEventRepositoryInterface;
use App\Auth\TokenRepositoryInterface;
use App\Auth\TokenService;
use App\Mail\AuthMailComposer;
use App\Mail\EmailTokenLinkFactory;
use App\Mail\MailerInterface;
use App\Mail\NullMailer;
use App\Session\SessionService;
use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Password-forgot page, reset-request submission, reset page and
 * reset submission.
 *
 * The handler exposes the route entry points and delegates each flow:
 * PasswordResetRequestFlow issues reset tokens, and
 * PasswordResetSubmissionFlow consumes them. CSRF and Turnstile
 * ordering, timing parity and stored-email-only mail rules live in
 * those flows.
 */
final class PasswordResetHandler
{
    private readonly PasswordResetRequestFlow $requests;

    private readonly PasswordResetSubmissionFlow $submissions;

    /**
     * @param null|Closure(string): ?string $storedEmailLookup
     */
    public function __construct(
        AccountRepositoryInterface $accounts,
        SessionService $sessions,
        PasswordPolicy $passwordPolicy,
        TokenService $tokens,
        ?TokenRepositoryInterface $tokenRepository,
        HttpSupport $http,
        private readonly AuthPageRenderer $pages,
        ?MailerInterface $mailer = null,
        ?EmailTokenLinkFactory $emailLinks = null,
        ?Closure $storedEmailLookup = null,
        ?SecurityEventRepositoryInterface $securityEvents = null,
        ?AuthMailComposer $authMail = null,
    ) {
        $resolvedMailer = $mailer ?? new NullMailer();
        $resolvedEmailLinks = $emailLinks ?? new EmailTokenLinkFactory('https://wow.example.com');
        $storedEmails = new StoredEmailResolver($storedEmailLookup);

        $this->requests = new PasswordResetRequestFlow(
            $accounts,
            $tokens,
            $tokenRepository,
            $http,
            $resolvedMailer,
            $resolvedEmailLinks,
            $storedEmails,
            $authMail,
        );
        $this->submissions = new PasswordResetSubmissionFlow(
            $accounts,
            $sessions,
            $passwordPolicy,
            $tokens,
            $tokenRepository,
            $http,
            $resolvedMailer,
            $storedEmails,
            new AuthSecurityEventRecorder($securityEvents),
        );
    }

    public function passwordForgotPage(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->pages->renderAuthPage($request, $response, 'auth/forgot.twig', []);
    }

    public function passwordResetPage(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $query = $request->getQueryParams();
        $token = $query['token'] ?? $query['reset_token'] ?? '';
        $username = $query['username'] ?? '';

        return $this->pages->renderAuthPage($request, $response, 'auth/reset.twig', [
            'reset_token' => is_string($token) ? $token : '',
            'username' => is_string($username) ? $username : '',
        ]);
    }

    public function requestPasswordReset(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->requests->requestPasswordReset($request, $response);
    }

    public function resetPassword(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->submissions->resetPassword($request, $response);
    }
}
