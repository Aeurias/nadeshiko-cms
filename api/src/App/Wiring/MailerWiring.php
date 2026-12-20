<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use App\Mail\MailerFactory;
use App\Mail\MailerInterface;
use App\Mail\NullMailer;

final class MailerWiring
{
    /**
     * Production never selects the log mailer: it would persist
     * live token-bearing mail. MailerFactory throws on SMTP
     * misconfiguration or a production log selection, landing in
     * the fail-closed catch.
     */
    public static function create(SettingsValues $settings, bool $isProduction): MailerInterface
    {
        $mailEnvironment = static function (string $name) use ($settings): string {
            return match ($name) {
                'MAIL_TRANSPORT' => $settings->storedThenEnvironment('mail.transport', 'MAIL_TRANSPORT'),
                'MAIL_SMTP_HOST' => $settings->storedThenEnvironment('mail.smtp_host', 'MAIL_SMTP_HOST'),
                'MAIL_SMTP_PORT' => $settings->storedThenEnvironment('mail.smtp_port', 'MAIL_SMTP_PORT'),
                'MAIL_SMTP_ENCRYPTION' => $settings->storedThenEnvironment('mail.smtp_encryption', 'MAIL_SMTP_ENCRYPTION'),
                'MAIL_SMTP_USERNAME' => $settings->storedThenEnvironment('mail.smtp_username', 'MAIL_SMTP_USERNAME'),
                'MAIL_SMTP_PASSWORD' => $settings->secret('MAIL_SMTP_PASSWORD', 'mail.smtp_password'),
                'MAIL_FROM_ADDRESS' => $settings->storedThenEnvironment('mail.from_address', 'MAIL_FROM_ADDRESS'),
                'MAIL_FROM_NAME' => $settings->storedThenEnvironment('mail.from_name', 'MAIL_FROM_NAME'),
                'MAIL_SENDMAIL_DSN' => $settings->environment('MAIL_SENDMAIL_DSN'),
                default => $settings->environment($name),
            };
        };

        if ($isProduction && strtolower(trim($mailEnvironment('MAIL_TRANSPORT'))) === 'log') {
            return new NullMailer();
        }

        return MailerFactory::create($mailEnvironment);
    }
}
