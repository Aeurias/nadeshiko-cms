<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Http\RegisterHandler;
use App\Auth\CmsAccountSource;
use App\Auth\PasswordPolicy;
use App\Auth\TokenPurpose;
use App\Mail\EmailTokenLinkFactory;
use App\Session\CsrfService;
use Psr\Http\Message\ResponseInterface;

final class SecurityNotificationsEmailTest extends SecurityNotificationsTestCase
{
    public function testVerifiedEmailPromotionMailsOldAndNewAddresses(): void
    {
        $this->accounts->addAccount(self::ACCOUNT_ID, 'NewHero', 'secret123');
        $this->cmsAccounts->ensureForAccount(self::ACCOUNT_ID, CmsAccountSource::Registration);
        self::assertTrue($this->cmsAccounts->promoteVerifiedEmail(self::ACCOUNT_ID, 'old@example.com', $this->now));
        $this->cmsAccounts->savePendingEmail(self::ACCOUNT_ID, 'new@example.com');

        $response = $this->verifyEmail('verify-raw-token');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('auth/message.twig', $this->lastTemplate);
        self::assertSame('Email verified', $this->lastPageData['heading'] ?? null);

        self::assertCount(2, $this->mailer->sent);
        $oldMail = $this->mailer->sent[0] ?? null;
        $newMail = $this->mailer->sent[1] ?? null;
        self::assertNotNull($oldMail);
        self::assertNotNull($newMail);
        self::assertSame('old@example.com', $oldMail->to);
        self::assertSame('Your email address was changed', $oldMail->subject);
        self::assertSame('new@example.com', $newMail->to);
        self::assertSame('Your email address was changed', $newMail->subject);
        self::assertStringNotContainsString('verify-raw-token', $oldMail->textBody);
        self::assertStringNotContainsString('verify-raw-token', $newMail->textBody);
        self::assertStringNotContainsString('token=', $newMail->textBody);

        $record = $this->cmsAccounts->findByAccountId(self::ACCOUNT_ID);
        self::assertNotNull($record);
        self::assertSame('new@example.com', $record->verifiedEmail);
    }

    public function testFirstVerifiedEmailPromotionSendsNoMail(): void
    {
        $this->accounts->addAccount(self::ACCOUNT_ID, 'NewHero', 'secret123');
        $this->cmsAccounts->ensureForAccount(self::ACCOUNT_ID, CmsAccountSource::Registration);
        $this->cmsAccounts->savePendingEmail(self::ACCOUNT_ID, 'new@example.com');

        $response = $this->verifyEmail('verify-raw-token');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Email verified', $this->lastPageData['heading'] ?? null);
        self::assertSame([], $this->mailer->sent);

        $record = $this->cmsAccounts->findByAccountId(self::ACCOUNT_ID);
        self::assertNotNull($record);
        self::assertSame('new@example.com', $record->verifiedEmail);
    }

    private function verifyEmail(string $rawToken): ResponseInterface
    {
        $this->tokenRepository->save(
            'NEWHERO',
            TokenPurpose::EmailVerification,
            $this->tokenService->hash($rawToken),
            $this->now->modify('+1 hour'),
        );
        $handler = new RegisterHandler(
            $this->accounts,
            new PasswordPolicy(),
            $this->tokenService,
            $this->tokenRepository,
            fn (string $u, string $s, string $v): int => $this->accounts->createAccount($u, $s, $v),
            $this->http,
            $this->pages,
            $this->mailer,
            new EmailTokenLinkFactory('https://cms.example.com'),
            $this->storedEmailLookup(),
            $this->securityEvents,
            $this->cmsAccounts,
        );

        $csrfToken = $this->csrfService->issuePreAuthToken();

        return $handler->verifyEmail(
            $this->postRequest(
                '/auth/verify-email',
                [CsrfService::COOKIE_NAME => $this->csrfService->preAuthCookieValue($csrfToken)],
                ['token' => $rawToken, '_csrf' => $csrfToken],
            ),
            $this->response(),
        );
    }
}
