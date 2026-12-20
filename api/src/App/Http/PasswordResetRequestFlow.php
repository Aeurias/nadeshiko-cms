<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Auth\AccountRepositoryInterface;
use App\Auth\Srp6Verifier;
use App\Auth\TokenPurpose;
use App\Auth\TokenRepositoryInterface;
use App\Auth\TokenService;
use App\Mail\AuthMailComposer;
use App\Mail\EmailTokenLinkFactory;
use App\Mail\MailDeliveryException;
use App\Mail\MailerInterface;
use App\Mail\OutgoingEmail;
use App\RateLimit\RateLimitScope;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Password reset request submission.
 *
 * CSRF runs before Turnstile, and both run before any repository
 * call. Reset mail is addressed only to the stored account email
 * resolved through StoredEmailResolver, never to a request-supplied
 * address; with no stored email nothing is sent. The answer is
 * identical whether or not the account exists.
 */
final class PasswordResetRequestFlow
{
    public function __construct(
        private readonly AccountRepositoryInterface $accounts,
        private readonly TokenService $tokens,
        private readonly ?TokenRepositoryInterface $tokenRepository,
        private readonly HttpSupport $http,
        private readonly MailerInterface $mailer,
        private readonly EmailTokenLinkFactory $emailLinks,
        private readonly StoredEmailResolver $storedEmails,
        private readonly ?AuthMailComposer $authMail = null,
    ) {
    }

    public function requestPasswordReset(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $values = $this->http->formValues($request);
        $failure = $this->http->requireCsrfAndTurnstile($request, $response, $values, 'password-reset-request');
        if ($failure !== null) {
            return $failure;
        }

        $username = HttpSupport::stringValue($values, 'username');
        if ($username === '') {
            $username = HttpSupport::stringValue($values, 'email');
        }

        $clientIp = $this->http->clientIp($request);
        $ipIdentifier = HttpSupport::rateLimitIpIdentifier($clientIp);
        $accountIdentifier = HttpSupport::rateLimitAccountIdentifier($username);
        $ipDecision = $this->http->checkRateLimit(RateLimitScope::ResetIp->value, $ipIdentifier);
        $accountDecision = $this->http->checkRateLimit(RateLimitScope::ResetAccount->value, $accountIdentifier);
        if (!$ipDecision->allowed || !$accountDecision->allowed) {
            return HttpSupport::rateLimitedResponse(
                $response,
                max($ipDecision->retryAfterSeconds, $accountDecision->retryAfterSeconds),
            );
        }

        if ($username !== '' && $this->tokenRepository !== null) {
            $account = $this->accounts->findByUsername(Srp6Verifier::asciiUpperOnlyLatin($username));
            if ($account !== null) {
                $canonicalUsername = Srp6Verifier::asciiUpperOnlyLatin($account->username);
                $issued = $this->tokens->generate(TokenPurpose::PasswordReset);
                $this->tokenRepository->replaceActive(
                    $canonicalUsername,
                    TokenPurpose::PasswordReset,
                    $issued->tokenHash,
                    $issued->expiresAt,
                );
                $this->sendResetEmail($canonicalUsername, $issued->rawToken);
            } else {
                // Timing parity for unknown accounts (F-05): do the
                // same token generation and repository write shape
                // as the found branch, then discard everything. No
                // token is saved and no mail is sent.
                $this->tokens->generate(TokenPurpose::PasswordReset);
                $this->tokenRepository->deleteActiveForUsername(
                    Srp6Verifier::asciiUpperOnlyLatin($username),
                    TokenPurpose::PasswordReset,
                );
            }
        }

        // Every reset request counts against both buckets, found
        // or not, so probing unknown usernames is throttled too.
        // Success is never recorded here: that would erase the
        // very counters that limit repeat issuance.
        $this->http->recordRateLimitFailure(RateLimitScope::ResetIp->value, $ipIdentifier);
        $this->http->recordRateLimitFailure(RateLimitScope::ResetAccount->value, $accountIdentifier);

        // Identical answer whether or not the account exists: the
        // response must never reveal if a reset link was issued.
        return HttpSupport::jsonResponse($response, 200, ['status' => 'ok']);
    }

    /**
     * Sends the reset link only inside the account-found branch,
     * addressed only to the stored account email. A request
     * supplied address is never used as a recipient, and with no
     * stored email (or no lookup wired) nothing is sent.
     */
    private function sendResetEmail(string $canonicalUsername, string $rawToken): void
    {
        $recipient = $this->storedEmails->resolve($canonicalUsername);
        if ($recipient === '') {
            return;
        }

        try {
            $this->mailer->send(
                $this->authMail?->passwordReset($recipient, $rawToken)
                    ?? new OutgoingEmail(
                        to: $recipient,
                        subject: 'Reset your password',
                        textBody: 'Reset your password by opening this link: '
                            . $this->emailLinks->passwordResetUrl($rawToken),
                    ),
            );
        } catch (MailDeliveryException|InvalidArgumentException) {
            // Swallowed: the identical generic answer must hold
            // whether or not delivery succeeded.
        }
    }
}
