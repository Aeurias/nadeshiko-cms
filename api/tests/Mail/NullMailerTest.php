<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Mail;

use App\Mail\MailerInterface;
use App\Mail\NullMailer;
use App\Mail\OutgoingEmail;
use PHPUnit\Framework\TestCase;

final class NullMailerTest extends TestCase
{
    public function testSendDiscardsSilently(): void
    {
        $mailer = new NullMailer();
        $email = new OutgoingEmail(
            'player@example.com',
            'Verify your email',
            'Verify: https://example.com/auth/verify-email?token=abc',
        );

        $mailer->send($email);

        $this->addToAssertionCount(1);
    }

    public function testSendAcceptsRepeatedMessages(): void
    {
        $mailer = new NullMailer();

        $mailer->send(new OutgoingEmail('one@example.com', 'One', 'First body'));
        $mailer->send(new OutgoingEmail('two@example.com', 'Two', 'Second body'));

        $this->addToAssertionCount(1);
    }
}
