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
use App\Auth\PasswordPolicy;
use App\RateLimit\RateLimitScope;
use App\Auth\SecurityEventRepositoryInterface;
use App\Auth\Srp6Verifier;
use App\Auth\TokenPurpose;
use App\Auth\TokenRepositoryInterface;
use App\Auth\TokenService;
use App\Auth\WebsiteBanRepositoryInterface;
use App\Mail\EmailTokenLinkFactory;
use App\Mail\MailDeliveryException;
use App\Mail\MailerInterface;
use App\Mail\OutgoingEmail;
use App\Session\SessionRecord;
use App\Session\SessionService;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Authenticated verified email change: step-up page and submission.
 *
 * Submitting re-proves the current password in this request. That
 * proof is the freshness gate, and it is stronger than a stepUpAt
 * timestamp still inside a 300-second window, because the password
 * was verified moments ago rather than merely some time earlier.
 * SessionService::markStepUp() still records the proof on the
 * session after the password check, for any later consumer.
 *
 * The new address is saved as pending only. The verified address,
 * and the game account email mirrored from it, stay untouched until
 * the verification link is confirmed. Promotion happens in
 * RegisterHandler::verifyEmail(), which prefers the CMS pending
 * email, promotes it to verified and then mirrors it onto the game
 * account, so no change is needed there. For the same reason this
 * handler records no EmailChanged event: that event means the
 * change completed, not that it was requested.
 *
 * Verification mail is addressed to the same address the token is
 * bound to, so a concurrent submission cannot redirect a link to an
 * address its token does not cover.
 *
 * PasswordPolicy and the security-event store are injected for
 * wiring symmetry and stored but not read yet: this flow validates
 * no new password, so the web password rules must not gate the
 * current (possibly legacy) password, and no event is recorded
 * until promotion completes, as set out above.
 */
final class EmailChangeHandler
{
    public function __construct(
        private readonly AccountRepositoryInterface $accounts,
        private readonly SessionService $sessions,
        private readonly HttpSupport $http,
        private readonly AuthPageRenderer $pages,
        // @phpstan-ignore property.onlyWritten
        private readonly PasswordPolicy $passwordPolicy,
        private readonly CmsAccountRepositoryInterface $cmsAccounts,
        private readonly TokenService $tokens,
        private readonly ?TokenRepositoryInterface $tokenRepository,
        private readonly MailerInterface $mailer,
        private readonly EmailTokenLinkFactory $emailLinks,
        // @phpstan-ignore property.onlyWritten
        private readonly ?SecurityEventRepositoryInterface $securityEvents = null,
        private readonly ?WebsiteBanRepositoryInterface $websiteBans = null,
    ) {
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $session = $this->sessionFromRequest($request);
        if ($session === null) {
            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        $claimFailure = HttpSupport::requireVerifiedClaim($session);
        if ($claimFailure !== null) {
            return $claimFailure;
        }

        return $this->pages->renderAuthPage($request, $response, 'auth/email-change.twig', [
            'email' => $this->verifiedEmailForAccount($session->accountId),
            'csrf_token' => $this->http->sessionCsrfTokenFromRequest($request),
        ]);
    }

    public function change(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $values = $this->http->formValues($request);
        $failure = $this->http->requireCsrf($request, $response, $values);
        if ($failure !== null) {
            return $failure;
        }

        $rawToken = $this->http->sessionTokenFromRequest($request);
        $session = $rawToken === '' ? null : $this->sessions->find($rawToken);
        if ($session === null) {
            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        if ($this->websiteBans !== null
            && $this->websiteBans->isBanned($session->accountId, new DateTimeImmutable('now', new DateTimeZone('UTC')))) {
            $this->sessions->destroyAllForAccount($session->accountId);

            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        $claimFailure = HttpSupport::requireVerifiedClaim($session);
        if ($claimFailure !== null) {
            return $claimFailure;
        }

        $limiterIdentifier = (string) $session->accountId;
        $decision = $this->http->checkRateLimit(RateLimitScope::PasswordChange->value, $limiterIdentifier);
        if (!$decision->allowed) {
            return HttpSupport::rateLimitedResponse($response, $decision->retryAfterSeconds);
        }

        $account = $this->accounts->findById($session->accountId);
        if ($account === null) {
            return HttpSupport::jsonResponse($response, 401, ['error' => 'invalid_credentials']);
        }

        $canonicalUsername = Srp6Verifier::asciiUpperOnlyLatin($account->username);
        $currentPassword = HttpSupport::stringValue($values, 'current_password');
        if (!Srp6Verifier::verify($canonicalUsername, $currentPassword, $account->salt, $account->verifier)) {
            $this->http->recordRateLimitFailure(RateLimitScope::PasswordChange->value, $limiterIdentifier);

            return HttpSupport::jsonResponse($response, 400, ['error' => 'invalid_credentials']);
        }

        // The password was proved in this request, so the step-up
        // is fresh by construction; markStepUp records that proof.
        $this->sessions->markStepUp($rawToken);
        $this->http->recordRateLimitSuccess(RateLimitScope::PasswordChange->value, $limiterIdentifier);

        $email = mb_strtolower(trim(HttpSupport::stringValue($values, 'email')));
        if (
            $email === ''
            || mb_strlen($email) > 254
            || filter_var($email, FILTER_VALIDATE_EMAIL) === false
        ) {
            return HttpSupport::jsonResponse($response, 400, ['error' => 'invalid_email']);
        }

        $verifiedEmail = $this->verifiedEmailForAccount($session->accountId);
        if ($verifiedEmail !== '' && mb_strtolower(trim($verifiedEmail)) === $email) {
            return HttpSupport::jsonResponse($response, 400, ['error' => 'invalid_email']);
        }

        $this->cmsAccounts->ensureForAccount($session->accountId, CmsAccountSource::Claim);
        $this->cmsAccounts->savePendingEmail($session->accountId, $email);

        if ($this->tokenRepository !== null) {
            $issued = $this->tokens->generate(TokenPurpose::EmailVerification);
            $this->tokenRepository->replaceActive(
                $canonicalUsername,
                TokenPurpose::EmailVerification,
                $issued->tokenHash,
                $issued->expiresAt,
                $email,
            );
            $this->sendVerificationEmail($email, $issued->rawToken);
        }

        return HttpSupport::jsonResponse($response, 200, ['status' => 'ok']);
    }

    private function sessionFromRequest(ServerRequestInterface $request): ?SessionRecord
    {
        $token = $this->http->sessionTokenFromRequest($request);
        if ($token === '') {
            return null;
        }

        return $this->sessions->find($token);
    }

    private function verifiedEmailForAccount(int $accountId): string
    {
        $record = $this->cmsAccounts->findByAccountId($accountId);
        if ($record === null) {
            return '';
        }

        if ($record->verifiedEmail !== null && trim($record->verifiedEmail) !== '') {
            return $record->verifiedEmail;
        }

        if ($record->emailVerifiedAt !== null) {
            return $record->email ?? '';
        }

        return '';
    }

    private function sendVerificationEmail(string $recipient, string $rawToken): void
    {
        try {
            $this->mailer->send(new OutgoingEmail(
                to: $recipient,
                subject: 'Verify your email address',
                textBody: 'Verify your email address by opening this link: '
                    . $this->emailLinks->verifyEmailUrl($rawToken),
            ));
        } catch (MailDeliveryException|InvalidArgumentException) {
            // Best-effort: the pending address and token already
            // persist, and a mail failure must not change the answer.
        }
    }
}
