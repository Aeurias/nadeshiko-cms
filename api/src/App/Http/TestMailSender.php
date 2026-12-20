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
use App\Mail\MailDeliveryException;
use App\Mail\MailerInterface;
use App\Mail\OutgoingEmail;
use Closure;
use Psr\Http\Message\ResponseInterface;

/**
 * Sends the admin settings test email.
 *
 * The recipient only ever comes from the stored account email
 * lookup, never from request input. Missing mail or account
 * dependencies answer 503, an unknown account or stored address
 * answers 409, and a delivery failure answers 502.
 */
final class TestMailSender
{
    /**
     * @param null|Closure(string): ?string $storedEmailLookup
     */
    public function __construct(
        private readonly ?MailerInterface $mailer,
        private readonly ?AccountRepositoryInterface $accounts,
        private readonly ?Closure $storedEmailLookup,
    ) {
    }

    public function send(int $accountId, ResponseInterface $response): ResponseInterface
    {
        if ($this->mailer === null || $this->accounts === null || $this->storedEmailLookup === null) {
            return HttpSupport::jsonResponse($response, 503, ['error' => 'mail_unavailable']);
        }

        $account = $this->accounts->findById($accountId);
        if ($account === null) {
            return HttpSupport::jsonResponse($response, 409, ['error' => 'email_unavailable']);
        }

        $storedEmail = ($this->storedEmailLookup)(Srp6Verifier::asciiUpperOnlyLatin($account->username));
        if ($storedEmail === null || filter_var($storedEmail, FILTER_VALIDATE_EMAIL) === false) {
            return HttpSupport::jsonResponse($response, 409, ['error' => 'email_unavailable']);
        }

        try {
            $this->mailer->send(new OutgoingEmail(
                to: $storedEmail,
                subject: 'Test email from your CMS',
                textBody: "This is a test email from your CMS.\nMail delivery is working.\n",
            ));
        } catch (MailDeliveryException) {
            return HttpSupport::jsonResponse($response, 502, ['error' => 'mail_failed']);
        }

        return HttpSupport::jsonResponse($response, 200, ['status' => 'ok']);
    }
}
