<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Http\PasswordResetHandler;
use App\Auth\PasswordPolicy;
use App\Auth\Srp6Verifier;
use App\Auth\TokenPurpose;
use App\Mail\EmailTokenLinkFactory;
use App\Session\CsrfService;

final class SecurityNotificationsPasswordTest extends SecurityNotificationsTestCase
{
    public function testPasswordChangeSuccessSendsPasswordChangedMail(): void
    {
        $this->accounts->addAccount(self::ACCOUNT_ID, 'Hero', self::CURRENT_PASSWORD);

        $response = $this->changePassword();

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(1, $this->mailer->sent);
        $mail = $this->mailer->sent[0] ?? null;
        self::assertNotNull($mail);
        self::assertSame(self::STORED_EMAIL, $mail->to);
        self::assertSame('Your password was changed', $mail->subject);
        self::assertStringNotContainsString(self::NEW_PASSWORD, $mail->textBody);
        self::assertStringNotContainsString(self::CURRENT_PASSWORD, $mail->textBody);
    }

    public function testPasswordChangeMailFailureDoesNotChangeResponse(): void
    {
        $this->accounts->addAccount(self::ACCOUNT_ID, 'Hero', self::CURRENT_PASSWORD);
        $this->mailer->throwsOnSend = true;

        $response = $this->changePassword();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"status":"ok"', (string) $response->getBody());
    }

    public function testPasswordResetCompletionSendsPasswordChangedMail(): void
    {
        $this->accounts->addAccount(self::ACCOUNT_ID, 'Hero', self::CURRENT_PASSWORD);
        $this->tokenRepository->save(
            self::CANONICAL_USERNAME,
            TokenPurpose::PasswordReset,
            $this->tokenService->hash('reset-raw-token-1'),
            $this->now->modify('+30 minutes'),
        );
        $handler = new PasswordResetHandler(
            $this->accounts,
            $this->sessionService,
            new PasswordPolicy(),
            $this->tokenService,
            $this->tokenRepository,
            $this->http,
            $this->pages,
            $this->mailer,
            new EmailTokenLinkFactory('https://cms.example.com'),
            $this->storedEmailLookup(),
            $this->securityEvents,
        );

        $csrfToken = $this->csrfService->issuePreAuthToken();
        $response = $handler->resetPassword(
            $this->postRequest(
                '/auth/password/reset',
                [CsrfService::COOKIE_NAME => $this->csrfService->preAuthCookieValue($csrfToken)],
                [
                    'token' => 'reset-raw-token-1',
                    'password' => self::NEW_PASSWORD,
                    'password_confirmation' => self::NEW_PASSWORD,
                    'cf-turnstile-response' => 'widget-token',
                    '_csrf' => $csrfToken,
                ],
            ),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(1, $this->mailer->sent);
        $mail = $this->mailer->sent[0] ?? null;
        self::assertNotNull($mail);
        self::assertSame(self::STORED_EMAIL, $mail->to);
        self::assertSame('Your password was changed', $mail->subject);
        self::assertStringNotContainsString(self::NEW_PASSWORD, $mail->textBody);
        self::assertStringNotContainsString('reset-raw-token-1', $mail->textBody);

        $account = $this->accounts->findByUsername(self::CANONICAL_USERNAME);
        self::assertNotNull($account);
        self::assertTrue(Srp6Verifier::verify(
            self::CANONICAL_USERNAME,
            self::NEW_PASSWORD,
            $account->salt,
            $account->verifier,
        ));
    }
}
