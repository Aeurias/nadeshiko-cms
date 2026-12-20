<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Mail;

use Closure;
use InvalidArgumentException;

/**
 * Selects the mailer for the configured MAIL_TRANSPORT value.
 *
 * 'smtp' builds an SmtpMailer from the MAIL_SMTP_* and MAIL_FROM_*
 * settings, 'sendmail' builds one from MAIL_SENDMAIL_DSN (default
 * sendmail://default), 'log' builds the development-only LogMailer, and every
 * other non-empty value is a wiring error. An empty value builds
 * the NullMailer. The LogMailer
 * production guard is left to throw here: selecting 'log' in
 * production is a wiring error and must not silently degrade.
 */
final class MailerFactory
{
    /**
     * @param Closure(string): string $env
     */
    public static function create(Closure $env): MailerInterface
    {
        $transport = strtolower(trim($env('MAIL_TRANSPORT')));
        if ($transport === 'smtp') {
            return SmtpMailer::fromConfig($env);
        }

        if ($transport === 'sendmail') {
            $dsn = trim($env('MAIL_SENDMAIL_DSN'));

            return SmtpMailer::fromDsn($dsn === '' ? 'sendmail://default' : $dsn, $env);
        }

        if ($transport === 'log') {
            return new LogMailer('/app/var/log/mails.jsonl');
        }

        if ($transport === '') {
            return new NullMailer();
        }

        // The admin form's "None" option posts the literal string
        // 'null', which means the same as an empty transport.
        if ($transport === 'null') {
            return new NullMailer();
        }

        throw new InvalidArgumentException('Mail transport is invalid.');
    }
}
