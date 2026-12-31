<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Mail;

use App\Mail\MailerInterface;
use App\Mail\MailDeliveryException;
use App\Mail\NullMailer;
use App\Mail\OutgoingEmail;
use PHPUnit\Framework\TestCase;

final class NullMailerTest extends TestCase
{
    public function testSendReportsUnconfiguredTransport(): void
    {
        $mailer = new NullMailer();
        $email = new OutgoingEmail(
            'player@example.com',
            'Verify your email',
            'Verify: https://example.com/auth/verify-email?token=abc',
        );

        try {
            $mailer->send($email);
            self::fail('Expected MailDeliveryException.');
        } catch (MailDeliveryException $exception) {
            self::assertSame('Mail transport is not configured.', $exception->getMessage());
        }
    }

    public function testSendAcceptsRepeatedMessages(): void
    {
        $mailer = new NullMailer();

        $failed = 0;
        foreach ([
            new OutgoingEmail('one@example.com', 'One', 'First body'),
            new OutgoingEmail('two@example.com', 'Two', 'Second body'),
        ] as $email) {
            try {
                $mailer->send($email);
            } catch (MailDeliveryException) {
                $failed++;
            }
        }

        self::assertSame(2, $failed);
    }
}
