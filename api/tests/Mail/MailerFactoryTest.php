<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Mail;

use App\Mail\LogMailer;
use App\Mail\MailerFactory;
use App\Mail\NullMailer;
use App\Mail\SmtpMailer;
use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class MailerFactoryTest extends TestCase
{
    private string|false $savedAppEnv = false;

    protected function setUp(): void
    {
        $this->savedAppEnv = getenv('APP_ENV');
        putenv('APP_ENV=local');
    }

    protected function tearDown(): void
    {
        if ($this->savedAppEnv === false) {
            putenv('APP_ENV');
        } else {
            putenv('APP_ENV=' . $this->savedAppEnv);
        }
        $this->savedAppEnv = false;
        parent::tearDown();
    }

    public function testEmptyTransportUsesNullMailer(): void
    {
        self::assertInstanceOf(NullMailer::class, MailerFactory::create($this->envFrom([])));
    }

    public function testTheAdminFormNoneOptionUsesNullMailer(): void
    {
        // The settings page's "None" option posts the literal 'null'.
        self::assertInstanceOf(NullMailer::class, MailerFactory::create($this->envFrom(['MAIL_TRANSPORT' => 'null'])));
    }

    public function testUnknownTransportThrowsInvalidArgument(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Mail transport is invalid.');

        MailerFactory::create($this->envFrom(['MAIL_TRANSPORT' => 'carrier-pigeon']));
    }

    public function testSmtpTransportCreatesSmtpMailer(): void
    {
        $mailer = MailerFactory::create($this->envFrom([
            'MAIL_TRANSPORT' => 'smtp',
            'MAIL_SMTP_HOST' => 'mailpit',
            'MAIL_SMTP_PORT' => '1025',
            'MAIL_SMTP_ENCRYPTION' => 'none',
        ]));

        self::assertInstanceOf(SmtpMailer::class, $mailer);
    }

    public function testSmtpTransportValueIsTrimmedAndLowerCased(): void
    {
        $mailer = MailerFactory::create($this->envFrom([
            'MAIL_TRANSPORT' => '  SMTP ',
            'MAIL_SMTP_HOST' => 'smtp.example.com',
        ]));

        self::assertInstanceOf(SmtpMailer::class, $mailer);
    }

    public function testLogTransportCreatesLogMailer(): void
    {
        $mailer = MailerFactory::create($this->envFrom(['MAIL_TRANSPORT' => 'log']));

        self::assertInstanceOf(LogMailer::class, $mailer);
    }

    public function testLogTransportInProductionPropagatesTheLogMailerGuard(): void
    {
        putenv('APP_ENV=production');

        try {
            MailerFactory::create($this->envFrom(['MAIL_TRANSPORT' => 'log']));
            self::fail('Expected InvalidArgumentException from the LogMailer guard in production.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame(
                'LogMailer must not be used when APP_ENV is production.',
                $exception->getMessage(),
            );
        }
    }

    public function testSendmailTransportBuildsMailerFromDsnWithEnvSender(): void
    {
        $mailer = MailerFactory::create($this->envFrom([
            'MAIL_TRANSPORT' => 'sendmail',
            'MAIL_FROM_ADDRESS' => 'cms@example.com',
        ]));

        self::assertInstanceOf(SmtpMailer::class, $mailer);
    }

    /**
     * @param array<string, string> $values
     *
     * @return Closure(string): string
     */
    private function envFrom(array $values): Closure
    {
        return static fn (string $key): string => $values[$key] ?? '';
    }
}
