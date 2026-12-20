<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Mail;

use App\Mail\AuthMailComposer;
use App\Mail\EmailTokenLinkFactory;
use App\Mail\MailBranding;
use App\Mail\MailTheme;
use PHPUnit\Framework\TestCase;

final class AuthMailComposerTest extends TestCase
{
    private function composer(): AuthMailComposer
    {
        return new AuthMailComposer(
            new EmailTokenLinkFactory('https://cms.example.com'),
            new MailTheme(new MailBranding(
                siteName: 'Example Realm',
                siteUrl: 'https://cms.example.com',
                privacyUrl: 'https://cms.example.com/privacy',
            )),
        );
    }

    public function testVerificationCarriesTheLinkInBothBodies(): void
    {
        $email = $this->composer()->verification('hero@example.com', 'raw-token');

        self::assertSame('hero@example.com', $email->to);
        self::assertSame('Verify your email address', $email->subject);
        self::assertStringContainsString('https://cms.example.com/auth/verify-email?token=raw-token', $email->textBody);
        self::assertNotNull($email->htmlBody);
        self::assertStringContainsString('https://cms.example.com/auth/verify-email?token=raw-token', $email->htmlBody);
        self::assertStringContainsString('Privacy', $email->htmlBody);
        self::assertStringContainsString('Privacy: https://cms.example.com/privacy', $email->textBody);
    }

    public function testPasswordResetCarriesTheLinkInBothBodies(): void
    {
        $email = $this->composer()->passwordReset('hero@example.com', 'raw-token');

        self::assertSame('Reset your password', $email->subject);
        self::assertStringContainsString('https://cms.example.com/auth/password/reset?token=raw-token', $email->textBody);
        self::assertNotNull($email->htmlBody);
        self::assertStringContainsString('https://cms.example.com/auth/password/reset?token=raw-token', $email->htmlBody);
    }
}
