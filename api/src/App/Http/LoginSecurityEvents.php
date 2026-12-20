<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Auth\SecurityEventRepositoryInterface;
use App\Auth\SecurityEventType;
use App\Mail\MailDeliveryException;
use App\Mail\MailerInterface;
use App\Mail\OutgoingEmail;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Best-effort security events and new-sign-in alerts for login.
 *
 * Recording never changes the authentication answer: repository
 * failures are swallowed, and event contents are never logged here.
 * The new-sign-in check runs before the current success is recorded,
 * so only previous events count. Every failure in the alert path
 * leaves the answer unchanged too.
 */
final class LoginSecurityEvents
{
    /**
     * @param null|Closure(string): ?string $storedEmailLookup
     */
    public function __construct(
        private readonly ?SecurityEventRepositoryInterface $securityEvents,
        private readonly ?MailerInterface $mailer,
        private readonly ?Closure $storedEmailLookup,
    ) {
    }

    public function record(
        ?int $accountId,
        ?string $canonicalUsername,
        SecurityEventType $type,
        ?string $authMethod,
        ?string $ipAddress,
        ?string $userAgent,
    ): void {
        if ($this->securityEvents === null) {
            return;
        }

        try {
            $this->securityEvents->record(
                $accountId,
                $canonicalUsername,
                $type,
                $authMethod,
                $ipAddress,
                $userAgent,
            );
        } catch (Throwable) {
            // Best-effort: security-event storage must never change
            // the authentication answer, and event contents are
            // never logged here.
        }
    }

    /**
     * Alerts the stored address when a successful sign-in came from
     * a network the account has not used before.
     *
     * The first successful sign-in on an account sends nothing:
     * with no earlier success to compare against, every new account
     * would otherwise receive a false 'unrecognised' alert.
     */
    public function notifyPossibleNewSignIn(
        int $accountId,
        string $canonicalUsername,
        string $ipAddress,
        string $userAgent,
    ): void {
        if ($this->mailer === null || $this->storedEmailLookup === null || $this->securityEvents === null) {
            return;
        }

        try {
            $previousEvents = $this->securityEvents->listForAccount($accountId, 20);
        } catch (Throwable) {
            return;
        }

        $hasEarlierSuccess = false;
        foreach ($previousEvents as $previousEvent) {
            if ($previousEvent->eventType !== SecurityEventType::LoginSuccess) {
                continue;
            }

            $hasEarlierSuccess = true;
            if ($ipAddress !== '' && $previousEvent->ipAddress === $ipAddress) {
                return;
            }
        }

        if (!$hasEarlierSuccess) {
            return;
        }

        $recipient = $this->storedEmailFor($canonicalUsername);
        if ($recipient === '') {
            return;
        }

        $deviceLabel = mb_substr(trim($userAgent), 0, 80, 'UTF-8');
        $textBody = 'We noticed a sign-in to your account from a network we do not recognise.'
            . "\n\n"
            . ($ipAddress !== '' ? 'IP address: ' . $ipAddress . "\n" : '')
            . ($deviceLabel !== '' ? 'Device: ' . $deviceLabel . "\n\n" : "\n")
            . 'If this was you, you can ignore this message.' . "\n"
            . 'If it was not you, change your password straight away and check your active sessions.';

        try {
            $this->mailer->send(new OutgoingEmail(
                to: $recipient,
                subject: 'New sign-in to your account',
                textBody: $textBody,
            ));
        } catch (MailDeliveryException|InvalidArgumentException) {
            // Best-effort: the sign-in has already succeeded, and
            // a mail failure must not change the login answer.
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
