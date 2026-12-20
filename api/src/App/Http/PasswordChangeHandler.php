<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Auth\AccountRepositoryInterface;
use App\Auth\InvalidCredentialShapeException;
use App\Auth\PasswordPolicy;
use App\RateLimit\RateLimitScope;
use App\Auth\SecurityEventRepositoryInterface;
use App\Auth\SecurityEventType;
use App\Auth\Srp6Verifier;
use App\Auth\WebsiteBanRepositoryInterface;
use App\Mail\MailDeliveryException;
use App\Mail\MailerInterface;
use App\Mail\OutgoingEmail;
use App\Session\CsrfService;
use App\Session\SessionRecord;
use App\Session\SessionService;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * Authenticated password change for a signed-in session.
 *
 * CSRF runs before any repository call. The caller must already
 * hold a live session, taken from the session cookie and never
 * from a posted field: without one the answer is 401. The current
 * password is verified against the stored salt and verifier, so a
 * stolen session cookie alone cannot take over the credential. A
 * wrong current password records a LoginFailure event with the
 * 'password-change' method and never saves a new verifier. On
 * success every other session for the account is revoked, the
 * current session is marked as stepped up, and a PasswordChanged
 * event is recorded best-effort. A best-effort mail then tells
 * the stored address, looked up by canonical username, that the
 * password changed.
 */
final class PasswordChangeHandler
{
    public function __construct(
        private readonly AccountRepositoryInterface $accounts,
        private readonly SessionService $sessions,
        private readonly HttpSupport $http,
        private readonly AuthPageRenderer $pages,
        private readonly PasswordPolicy $passwordPolicy,
        private readonly ?SecurityEventRepositoryInterface $securityEvents = null,
        private readonly ?MailerInterface $mailer = null,
        /** @var null|Closure(string): ?string */
        private readonly ?Closure $storedEmailLookup = null,
        private readonly ?WebsiteBanRepositoryInterface $websiteBans = null,
    ) {
        $this->notifier = new PasswordChangeNotifier($mailer, $storedEmailLookup);
    }

    private readonly PasswordChangeNotifier $notifier;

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
        return $this->pages->renderAuthPage($request, $response, 'auth/password-change.twig', [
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

        $rawSessionToken = $this->http->sessionTokenFromRequest($request);
        $session = $rawSessionToken === ''
            ? null
            : $this->sessions->find($rawSessionToken);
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

        $currentPassword = HttpSupport::stringValue($values, 'current_password');
        $newPassword = HttpSupport::stringValue($values, 'password');

        $account = $this->accounts->findById($session->accountId);
        if ($account === null) {
            return HttpSupport::jsonResponse($response, 401, ['error' => 'invalid_credentials']);
        }

        $canonicalUsername = Srp6Verifier::asciiUpperOnlyLatin($account->username);
        $currentPasswordOk = Srp6Verifier::verify(
            $canonicalUsername,
            $currentPassword,
            $account->salt,
            $account->verifier,
        );
        if (!$currentPasswordOk) {
            $this->recordEvent(
                $account->id,
                $canonicalUsername,
                SecurityEventType::LoginFailure,
                'password-change',
                $this->http->clientIp($request),
                HttpSupport::userAgent($request),
            );

            $this->http->recordRateLimitFailure(RateLimitScope::PasswordChange->value, $limiterIdentifier);

            return HttpSupport::jsonResponse($response, 400, ['error' => 'invalid_credentials']);
        }

        $shape = $this->passwordPolicy->validatePassword($newPassword);
        if (!$shape->isValid()) {
            return HttpSupport::jsonResponse($response, 400, [
                'error' => 'invalid_password',
                'violations' => HttpSupport::violationCodes($shape->violations),
            ]);
        }

        if ($this->http->confirmationMismatch($values, $newPassword)) {
            return HttpSupport::jsonResponse($response, 400, ['error' => 'password_confirmation_mismatch']);
        }

        try {
            $registration = Srp6Verifier::makeRegistrationData($canonicalUsername, $newPassword);
        } catch (InvalidCredentialShapeException) {
            return HttpSupport::jsonResponse($response, 400, [
                'error' => 'invalid_password',
                'violations' => [],
            ]);
        }

        if (!$this->accounts->saveVerifierIfUnchanged(
            $account->id,
            $account->salt,
            $account->verifier,
            $registration->salt,
            $registration->verifier,
        )) {
            return HttpSupport::jsonResponse($response, 400, ['error' => 'invalid_credentials']);
        }

        $this->http->recordRateLimitSuccess(RateLimitScope::PasswordChange->value, $limiterIdentifier);
        $this->sessions->destroyAllForAccount($account->id, $rawSessionToken);
        $rotatedCsrf = $this->rotateCsrf($rawSessionToken);
        $this->markStepUp($rawSessionToken);
        $this->recordEvent(
            $account->id,
            $canonicalUsername,
            SecurityEventType::PasswordChanged,
            'password-change',
            $this->http->clientIp($request),
            HttpSupport::userAgent($request),
        );
        $this->notifier->notifyPasswordChanged($canonicalUsername);
        $answer = ['status' => 'ok'];
        if ($rotatedCsrf !== null) {
            $answer['csrf_token'] = $rotatedCsrf;
            $response = $response->withAddedHeader('Set-Cookie', HttpSupport::cookieHeader([
                'name' => CsrfService::SESSION_CSRF_COOKIE_NAME,
                'value' => $rotatedCsrf,
                'expires' => $session->absoluteExpiresAt->getTimestamp(),
                'path' => CsrfService::COOKIE_PATH,
                'domain' => null,
                'secure' => true,
                'httponly' => true,
                'samesite' => 'Lax',
            ]));
        }

        return HttpSupport::jsonResponse($response, 200, $answer);
    }

    /**
     * Rotates the surviving session's CSRF token after a credential
     * change. Best-effort: a failure keeps the old token usable.
     */
    private function rotateCsrf(string $rawSessionToken): ?string
    {
        try {
            return $this->sessions->rotateCsrfToken($rawSessionToken);
        } catch (Throwable) {
            return null;
        }
    }

    private function sessionFromRequest(ServerRequestInterface $request): ?SessionRecord
    {
        $token = $this->http->sessionTokenFromRequest($request);
        if ($token === '') {
            return null;
        }

        return $this->sessions->find($token);
    }

    private function markStepUp(string $rawToken): void
    {
        try {
            $this->sessions->markStepUp($rawToken);
        } catch (Throwable) {
            // Best-effort: the verifier has already rotated and the
            // other sessions are already revoked, so a step-up
            // failure must not change the answer.
        }
    }

    private function recordEvent(
        ?int $accountId,
        ?string $canonicalUsername,
        SecurityEventType $type,
        ?string $authMethod,
        ?string $ipAddress,
        ?string $userAgent,
    ): void {
        if ($this->securityEvents === null) {
            return;
        }

        try {
            $this->securityEvents->record(
                $accountId,
                $canonicalUsername,
                $type,
                $authMethod,
                $ipAddress,
                $userAgent,
            );
        } catch (Throwable) {
            // Best-effort: security-event storage must never change
            // the authentication answer, and event contents are
            // never logged here.
        }
    }
}
