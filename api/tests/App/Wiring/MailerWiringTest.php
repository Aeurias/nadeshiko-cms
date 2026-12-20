<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App\Wiring;

use App\App\Wiring\MailerWiring;
use App\App\Wiring\SettingsValues;
use App\Mail\NullMailer;
use App\Mail\SmtpMailer;
use App\Settings\SettingsEncryption;
use App\Settings\SiteSettingsService;
use PHPUnit\Framework\TestCase;

final class MailerWiringTest extends TestCase
{
    /**
     * @param array<string, string> $stored
     * @param array<string, string> $environment
     */
    private function settings(array $stored, array $environment): SettingsValues
    {
        return new SettingsValues(
            new SiteSettingsService(
                new WiringFakeSettingsRepository($stored),
                new SettingsEncryption(static fn (): string => str_repeat('k', 32)),
            ),
            static fn (string $name): string => $environment[$name] ?? '',
        );
    }

    public function testSmtpEnvironmentIsUsedWhenNothingIsStored(): void
    {
        // Regression: the transport fallback once asked the environment
        // for 'mail.transport' instead of 'MAIL_TRANSPORT', so it
        // resolved empty and every mail went to the NullMailer.
        $settings = $this->settings([], [
            'MAIL_TRANSPORT' => 'smtp',
            'MAIL_SMTP_HOST' => 'smtp.example.com',
            'MAIL_SMTP_PORT' => '587',
            'MAIL_SMTP_ENCRYPTION' => 'tls',
            'MAIL_FROM_ADDRESS' => 'noreply@example.com',
        ]);

        $mailer = MailerWiring::create($settings, true);

        self::assertInstanceOf(SmtpMailer::class, $mailer);
    }

    public function testStoredTransportWinsOverTheEnvironment(): void
    {
        $settings = $this->settings(['mail.transport' => 'null'], ['MAIL_TRANSPORT' => 'smtp']);

        self::assertInstanceOf(NullMailer::class, MailerWiring::create($settings, false));
    }

    public function testEmptyStoredTransportFallsBackToTheEnvironment(): void
    {
        $settings = $this->settings(['mail.transport' => ''], [
            'MAIL_TRANSPORT' => 'smtp',
            'MAIL_SMTP_HOST' => 'smtp.example.com',
            'MAIL_FROM_ADDRESS' => 'noreply@example.com',
        ]);

        self::assertInstanceOf(SmtpMailer::class, MailerWiring::create($settings, false));
    }

    public function testTheLogTransportNeverMailsInProduction(): void
    {
        $settings = $this->settings(['mail.transport' => 'log'], []);

        self::assertInstanceOf(NullMailer::class, MailerWiring::create($settings, true));
    }
}
