<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Auth\AccountRepositoryInterface;
use App\Auth\CmsAccountRepositoryInterface;
use App\Auth\CmsAccountSource;
use App\Auth\GameAccountRecord;
use App\Auth\SecurityEventType;
use App\Auth\Srp6Verifier;
use App\Auth\TokenPurpose;
use App\Auth\TokenRecord;
use App\Auth\TokenRepositoryInterface;
use App\Auth\TokenService;
use App\Mail\MailDeliveryException;
use App\Mail\MailerInterface;
use App\Mail\OutgoingEmail;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * Email verification landing page and confirmation.
 *
 * The landing page peeks at the token only: link scanners and
 * prefetchers must not burn it, so consumption happens solely on the
 * POST confirmation. A peek changes no account state; only the POST
 * consumes the token and promotes the verified email. Every failure
 * renders the same generic message.
 */
final class EmailVerificationFlow
{
    public function __construct(
        private readonly AccountRepositoryInterface $accounts,
        private readonly TokenService $tokens,
        private readonly ?TokenRepositoryInterface $tokenRepository,
        private readonly HttpSupport $http,
        private readonly AuthPageRenderer $pages,
        private readonly MailerInterface $mailer,
        private readonly StoredEmailResolver $storedEmails,
        private readonly AuthSecurityEventRecorder $securityEvents,
        private readonly ?CmsAccountRepositoryInterface $cmsAccounts,
    ) {
    }

    /**
     * The message template needs a confirmation form bound to
     * verify_token / verify_email_action (template follow-up); this
     * flow already supplies both variables.
     */
    public function verifyEmailPage(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $query = $request->getQueryParams();
        $rawToken = $query['token'] ?? $query['verify_token'] ?? '';
        $rawToken = is_string($rawToken) ? $rawToken : '';

        if ($this->findVerificationRecord($rawToken) !== null) {
            return $this->pages->renderAuthPage($request, $response, 'auth/message.twig', [
                'heading' => 'Confirm your email address',
                'message' => 'Confirm that you want to verify your email address.',
                'verify_token' => $rawToken,
                'verify_email_action' => '/auth/verify-email',
                // A live session's own token wins the CSRF gate, so a
                // signed-in visitor must post that one, not the
                // pre-auth pair.
                'csrf_token' => $this->http->liveSessionCsrfToken($request),
            ]);
        }

        return $this->pages->renderPublicPage($request, $response, 'auth/message.twig', [
            'heading' => 'Email verification',
            'message' => 'This verification link is invalid or has expired. Please register again or sign in.',
        ]);
    }

    /**
     * The only path that consumes a verification token. Gated on the
     * same peek plus consume(); every failure renders the generic
     * message.
     */
    public function verifyEmail(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $values = $this->http->formValues($request);
        $failure = $this->http->requireCsrf($request, $response, $values);
        if ($failure !== null) {
            return $failure;
        }

        $rawToken = HttpSupport::stringValue($values, 'token');
        if ($rawToken === '') {
            $rawToken = HttpSupport::stringValue($values, 'verify_token');
        }

        $record = $this->findVerificationRecord($rawToken);
        if ($record !== null && $this->tokenRepository !== null && $this->tokenRepository->consume($record->id)) {
            $this->recordEmailVerificationCompleted($request, $record);
            $this->promoteVerifiedEmailForRecord($record);

            return $this->pages->renderPublicPage($request, $response, 'auth/message.twig', [
                'heading' => 'Email verified',
                'message' => 'Your email address has been verified. You can now sign in to your account.',
            ]);
        }

        return $this->pages->renderPublicPage($request, $response, 'auth/message.twig', [
            'heading' => 'Email verification',
            'message' => 'This verification link is invalid or has expired. Please register again or sign in.',
        ]);
    }

    private function recordEmailVerificationCompleted(
        ServerRequestInterface $request,
        TokenRecord $record,
    ): void {
        $canonicalUsername = Srp6Verifier::asciiUpperOnlyLatin($record->username);
        $accountId = null;

        try {
            $account = $this->resolveAccountForRecord($record);
            if ($account !== null) {
                $accountId = $account->id;
                $canonicalUsername = Srp6Verifier::asciiUpperOnlyLatin($account->username);
            }
        } catch (Throwable) {
            $accountId = null;
        }

        $this->securityEvents->record(
            $accountId,
            $accountId !== null ? $canonicalUsername : $record->username,
            SecurityEventType::EmailVerificationCompleted,
            null,
            $this->http->clientIp($request),
            HttpSupport::userAgent($request),
        );
    }

    private function findVerificationRecord(string $rawToken): ?TokenRecord
    {
        if ($rawToken === '' || $this->tokenRepository === null) {
            return null;
        }

        $record = $this->tokenRepository->findActiveByHash(
            TokenPurpose::EmailVerification,
            $this->tokens->hash($rawToken),
        );
        if ($record === null || !$this->tokens->verify($rawToken, $record->tokenHash, $record->expiresAt)) {
            return null;
        }

        return $record;
    }

    /**
     * Claim tokens are keyed by canonical username when the claim
     * handler has an account lookup, and by the decimal account id
     * without one. A numeric key that names no username is therefore
     * resolved as an account id.
     */
    private function resolveAccountForRecord(TokenRecord $record): ?GameAccountRecord
    {
        $canonicalUsername = Srp6Verifier::asciiUpperOnlyLatin($record->username);
        $account = $this->accounts->findByUsername($canonicalUsername);
        if ($account !== null) {
            return $account;
        }

        if (ctype_digit($record->username)) {
            return $this->accounts->findById((int) $record->username);
        }

        return null;
    }

    /**
     * Best-effort promotion of the verified address into the CMS
     * account after a token is consumed. The success message never
     * changes when this fails.
     */
    private function promoteVerifiedEmailForRecord(TokenRecord $record): void
    {
        if ($this->cmsAccounts === null) {
            return;
        }

        try {
            $account = $this->resolveAccountForRecord($record);
            if ($account === null || $account->id < 1) {
                return;
            }

            $accountId = $account->id;
            $canonicalUsername = Srp6Verifier::asciiUpperOnlyLatin($account->username);

            $cmsRecord = $this->cmsAccounts->findByAccountId($accountId);
            $oldVerifiedEmail = $cmsRecord === null ? null : ($cmsRecord->verifiedEmail ?? $cmsRecord->email);
            $email = $cmsRecord?->pendingEmail;
            if ($email === null || trim($email) === '') {
                $email = $this->storedEmails->resolve($canonicalUsername);
            }

            $email = mb_strtolower(trim($email));
            if (
                $email === ''
                || mb_strlen($email) > 254
                || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            ) {
                return;
            }

            if ($record->email !== null && mb_strtolower(trim($record->email)) !== $email) {
                return;
            }

            $this->cmsAccounts->ensureForAccount($accountId, CmsAccountSource::Claim);
            $promoted = $this->cmsAccounts->promoteVerifiedEmail(
                $accountId,
                $email,
                new DateTimeImmutable('now', new DateTimeZone('UTC')),
            );
            if ($promoted) {
                $this->accounts->saveEmail($accountId, $email);
                $this->notifyEmailAddressChanged($oldVerifiedEmail, $email);
            }
        } catch (Throwable) {
            // Best-effort: the token is already consumed and the
            // verified message must stay unchanged.
        }
    }

    /**
     * Tells both stored addresses about a completed promotion.
     *
     * A first verification, or a promotion that confirms the same
     * address, is not a change: it sends nothing, so a new account
     * never receives a false 'address changed' alert. Only a real
     * change mails the old and new addresses, and both recipients
     * come from stored account state, never from the request.
     * Best-effort: a mail failure never changes the verified answer.
     */
    private function notifyEmailAddressChanged(?string $oldVerifiedEmail, string $newEmail): void
    {
        if ($oldVerifiedEmail === null) {
            return;
        }

        $oldRecipient = mb_strtolower(trim($oldVerifiedEmail), 'UTF-8');
        if ($oldRecipient === '' || $oldRecipient === $newEmail) {
            return;
        }

        if (filter_var($oldRecipient, FILTER_VALIDATE_EMAIL) !== false) {
            $this->sendEmailChangedNotification(
                $oldRecipient,
                'Your email address was changed to a new address on your account.'
                . "\n\n"
                . 'If you did not ask for this change, contact support straight away.',
            );
        }

        $this->sendEmailChangedNotification(
            $newEmail,
            'Your email address was changed.'
            . "\n\n"
            . 'This message confirms the new email address on your account.'
            . "\n\n"
            . 'If you did not ask for this change, contact support straight away.',
        );
    }

    private function sendEmailChangedNotification(string $recipient, string $textBody): void
    {
        try {
            $this->mailer->send(new OutgoingEmail(
                to: $recipient,
                subject: 'Your email address was changed',
                textBody: $textBody,
            ));
        } catch (MailDeliveryException|InvalidArgumentException) {
            // Best-effort: the promotion already succeeded, and a
            // mail failure must not change the verified answer.
        }
    }
}
