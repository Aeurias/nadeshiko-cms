<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Mail\MailDeliveryException;
use App\Mail\MailerInterface;
use App\Mail\OutgoingEmail;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Tells the stored address that a password changed.
 *
 * Best-effort, like security-event recording: a mail failure
 * never changes the success answer. The recipient is the
 * account's stored address, resolved by canonical username,
 * never an address from the request.
 */
final readonly class PasswordChangeNotifier
{
    /**
     * @param null|Closure(string): ?string $storedEmailLookup
     */
    public function __construct(
        private ?MailerInterface $mailer = null,
        private ?Closure $storedEmailLookup = null,
    ) {
    }

    public function notifyPasswordChanged(string $canonicalUsername): void
    {
        if ($this->mailer === null) {
            return;
        }

        $recipient = $this->storedEmailFor($canonicalUsername);
        if ($recipient === '') {
            return;
        }

        try {
            $this->mailer->send(new OutgoingEmail(
                to: $recipient,
                subject: 'Your password was changed',
                textBody: 'Your password was changed.'
                    . "\n\n"
                    . 'If you did not ask for this change, change your password straight away and contact support.',
            ));
        } catch (MailDeliveryException|InvalidArgumentException) {
            // Best-effort: the verifier already rotated, and a
            // mail failure must not change the answer.
        }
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
