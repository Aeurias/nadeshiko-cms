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
use App\Mail\EmailTokenLinkFactory;
use App\Mail\MailDeliveryException;
use App\Mail\MailerInterface;
use App\Mail\OutgoingEmail;
use App\Session\SessionService;
use Closure;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * Forced password reset for an admin-chosen account.
 *
 * Mail goes only to the stored account email, never to a
 * request-supplied address.
 */
final class AdminOpsPasswordReset
{
    /**
     * @param null|Closure(string): ?string $storedEmailLookup
     */
    public function __construct(
        private readonly AdminOpsRequestGate $gate,
        private readonly AccountRepositoryInterface $accounts,
        private readonly SessionService $sessions,
        private readonly TokenService $tokens,
        private readonly ?TokenRepositoryInterface $tokenRepository,
        private readonly MailerInterface $mailer,
        private readonly EmailTokenLinkFactory $emailLinks,
        private readonly ?Closure $storedEmailLookup,
    ) {
    }

    public function forcePasswordReset(
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): ResponseInterface {
        $gate = $this->gate->gate($request, $response);
        if ($gate instanceof ResponseInterface) {
            return $gate;
        }

        $accountId = AdminOpsFormValues::accountId($gate['values']);
        if ($accountId === null) {
            return HttpSupport::jsonResponse($response, 400, ['error' => 'invalid_account']);
        }

        $account = $this->accounts->findById($accountId);
        if ($account === null) {
            return HttpSupport::jsonResponse($response, 404, ['error' => 'account_not_found']);
        }

        $canonicalUsername = Srp6Verifier::asciiUpperOnlyLatin($account->username);
        $recipient = $this->storedEmailFor($canonicalUsername);
        if ($recipient === '') {
            return HttpSupport::jsonResponse($response, 409, ['error' => 'email_unavailable']);
        }

        if ($this->tokenRepository === null) {
            return HttpSupport::jsonResponse($response, 503, ['error' => 'token_unavailable']);
        }

        $issued = $this->tokens->generate(TokenPurpose::PasswordReset);
        if (!$this->sendResetEmail($recipient, $issued->rawToken)) {
            return HttpSupport::jsonResponse($response, 502, ['error' => 'mail_failed']);
        }
        $this->tokenRepository->replaceActive(
            $canonicalUsername,
            TokenPurpose::PasswordReset,
            $issued->tokenHash,
            $issued->expiresAt,
        );
        $this->sessions->destroyAllForAccount($accountId);

        return HttpSupport::jsonResponse($response, 200, ['status' => 'ok']);
    }

    /**
     * A request-supplied address is never used as a recipient.
     */
    private function sendResetEmail(string $recipient, string $rawToken): bool
    {
        try {
            $this->mailer->send(new OutgoingEmail(
                to: $recipient,
                subject: 'Reset your password',
                textBody: 'Reset your password by opening this link: '
                    . $this->emailLinks->passwordResetUrl($rawToken),
            ));
        } catch (MailDeliveryException|InvalidArgumentException) {
            return false;
        }

        return true;
    }

    private function storedEmailFor(string $canonicalUsername): string
    {
        if ($this->storedEmailLookup === null) {
            return '';
        }

        try {
            $stored = ($this->storedEmailLookup)($canonicalUsername);
        } catch (Throwable) {
            return '';
        }

        if ($stored === null) {
            return '';
        }

        $stored = trim($stored);

        return filter_var($stored, FILTER_VALIDATE_EMAIL) === false ? '' : $stored;
    }
}
