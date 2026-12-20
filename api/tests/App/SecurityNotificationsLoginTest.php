<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\Auth\SecurityEventType;

final class SecurityNotificationsLoginTest extends SecurityNotificationsTestCase
{
    public function testLoginFromUnrecognisedIpSendsNewSignInMailToStoredAddress(): void
    {
        $this->accounts->addAccount(self::ACCOUNT_ID, 'Hero', 'correct-horse');
        $this->securityEvents->seedPrevious(self::ACCOUNT_ID, SecurityEventType::LoginSuccess, '198.51.100.7');

        $response = $this->loginAs('Hero', 'correct-horse', '203.0.113.9');

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(1, $this->mailer->sent);
        $mail = $this->mailer->sent[0] ?? null;
        self::assertNotNull($mail);
        self::assertSame(self::STORED_EMAIL, $mail->to);
        self::assertSame('New sign-in to your account', $mail->subject);
        self::assertStringContainsString('203.0.113.9', $mail->textBody);
        self::assertStringContainsString('TestBrowser/1.0', $mail->textBody);
        self::assertStringNotContainsString('token=', $mail->textBody);
    }

    public function testFirstEverLoginSendsNoNewSignInMail(): void
    {
        $this->accounts->addAccount(self::ACCOUNT_ID, 'Hero', 'correct-horse');

        $response = $this->loginAs('Hero', 'correct-horse', '203.0.113.9');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $this->mailer->sent);
    }

    public function testLoginFromRecognisedIpSendsNoMail(): void
    {
        $this->accounts->addAccount(self::ACCOUNT_ID, 'Hero', 'correct-horse');
        $this->securityEvents->seedPrevious(self::ACCOUNT_ID, SecurityEventType::LoginSuccess, '203.0.113.9');

        $response = $this->loginAs('Hero', 'correct-horse', '203.0.113.9');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $this->mailer->sent);
    }

    public function testLoginFromUnrecognisedIpWithoutStoredEmailSendsNoMail(): void
    {
        $this->accounts->addAccount(self::ACCOUNT_ID, 'Hero', 'correct-horse');
        $handler = $this->makeLoginHandler(storedEmailLookup: static fn (string $username): ?string => null);

        $response = $this->loginAs('Hero', 'correct-horse', '203.0.113.9', $handler);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $this->mailer->sent);
    }

    public function testLoginWithoutSecurityEventsSendsNoMail(): void
    {
        $this->accounts->addAccount(self::ACCOUNT_ID, 'Hero', 'correct-horse');
        $handler = $this->makeLoginHandler(withSecurityEvents: false);

        $response = $this->loginAs('Hero', 'correct-horse', '203.0.113.9', $handler);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $this->mailer->sent);
    }
}
