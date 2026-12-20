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
use App\Auth\SecurityEventRepositoryInterface;
use App\Auth\SecurityEventType;
use App\Auth\Srp6Verifier;
use App\Auth\WebsiteBanRepositoryInterface;
use App\Mail\MailerInterface;
use App\RateLimit\RateLimitScope;
use App\Session\SessionService;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * Login page, login submission and logout.
 *
 * CSRF runs before Turnstile, and both run before any repository
 * call. Unknown users verify against a fixed dummy pair so the SRP6
 * recompute runs either way, then both failures answer with the same
 * generic error. A successful sign-in from a network with no earlier
 * successful sign-in sends a best-effort alert to the stored email
 * address when the mailer, the stored-email lookup and the
 * security-event repository are all wired.
 */
final class LoginHandler
{
    private readonly LoginSecurityEvents $securityEvents;

    private readonly LoginSessionCookies $cookies;

    private readonly LoginPageRenderer $pageRenderer;

    public function __construct(
        private readonly AccountRepositoryInterface $accounts,
        private readonly SessionService $sessions,
        private readonly HttpSupport $http,
        private readonly AuthPageRenderer $pages,
        ?SecurityEventRepositoryInterface $securityEvents = null,
        private readonly ?CmsAccountRepositoryInterface $cmsAccounts = null,
        /** @var null|Closure(): list<string> */
        ?Closure $oauthProvidersProvider = null,
        ?MailerInterface $mailer = null,
        /** @var null|Closure(string): ?string */
        ?Closure $storedEmailLookup = null,
        private readonly ?WebsiteBanRepositoryInterface $websiteBans = null,
    ) {
        $this->securityEvents = new LoginSecurityEvents($securityEvents, $mailer, $storedEmailLookup);
        $this->cookies = new LoginSessionCookies($sessions);
        $this->pageRenderer = new LoginPageRenderer($http, $sessions, $pages, $oauthProvidersProvider);
    }

    public function loginPage(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->pageRenderer->render($request, $response);
    }

    public function login(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $values = $this->http->formValues($request);
        $failure = $this->http->requireCsrfAndTurnstile($request, $response, $values, 'login');
        if ($failure !== null) {
            // A browser form gets the page back with a fresh token
            // instead of a raw JSON line, whether the form had
            // expired or the security check failed.
            if ($failure->getStatusCode() === 400 && str_contains($request->getHeaderLine('Accept'), 'text/html')) {
                return $this->pageRenderer->render(
                    $request,
                    $response,
                    'The form expired or the security check failed. Please try again.',
                    ['username' => LoginFormValues::from($values)->username],
                );
            }

            return $failure;
        }

        $input = LoginFormValues::from($values);
        $username = $input->username;
        $password = $input->password;

        $clientIp = $this->http->clientIp($request);
        $ipIdentifier = HttpSupport::rateLimitIpIdentifier($clientIp);
        $accountIdentifier = HttpSupport::rateLimitAccountIdentifier($username);
        $ipDecision = $this->http->checkRateLimit(RateLimitScope::LoginIp->value, $ipIdentifier);
        $accountDecision = $this->http->checkRateLimit(RateLimitScope::LoginAccount->value, $accountIdentifier);
        if (!$ipDecision->allowed || !$accountDecision->allowed) {
            // Rate-limit-denied attempts are not recorded as security
            // events: an attacker flooding the login endpoint could
            // otherwise fill security_events storage with denied rows
            // before any credential check runs.
            return HttpSupport::rateLimitedResponse(
                $response,
                max($ipDecision->retryAfterSeconds, $accountDecision->retryAfterSeconds),
            );
        }

        $canonicalUsername = Srp6Verifier::asciiUpperOnlyLatin($username);
        $account = $this->accounts->findByUsername($canonicalUsername);

        $salt = $account === null ? self::dummySalt() : $account->salt;
        $expectedVerifier = $account === null ? self::dummyVerifier() : $account->verifier;
        $passwordOk = Srp6Verifier::verify($canonicalUsername, $password, $salt, $expectedVerifier);

        if ($account === null || !$passwordOk) {
            $this->http->recordRateLimitFailure(RateLimitScope::LoginIp->value, $ipIdentifier);
            $this->http->recordRateLimitFailure(RateLimitScope::LoginAccount->value, $accountIdentifier);
            $this->securityEvents->record(
                $account?->id,
                $canonicalUsername,
                SecurityEventType::LoginFailure,
                'password',
                $this->http->clientIp($request),
                HttpSupport::userAgent($request),
            );

            // A browser form gets the page back with one generic
            // message, never a distinction between an unknown user and
            // a wrong password. API posts keep the JSON answer.
            if (str_contains($request->getHeaderLine('Accept'), 'text/html')) {
                return $this->pageRenderer->render(
                    $request,
                    $response,
                    'The username or password is incorrect.',
                    ['username' => $username],
                );
            }

            return HttpSupport::jsonResponse($response, 401, ['error' => 'invalid_credentials']);
        }

        // A website ban is enforced here as well as on profile pages:
        // otherwise a banned account signs in again and keeps acting
        // through handlers that read the session directly. Checked
        // only after the password verified, so it is not an oracle.
        if ($this->websiteBans !== null
            && $this->websiteBans->isBanned($account->id, new DateTimeImmutable('now', new DateTimeZone('UTC')))) {
            $this->sessions->destroyAllForAccount($account->id);
            $this->securityEvents->record(
                $account->id,
                $canonicalUsername,
                SecurityEventType::LoginFailure,
                'password',
                $this->http->clientIp($request),
                HttpSupport::userAgent($request),
            );

            return HttpSupport::jsonResponse($response, 403, ['error' => 'account_suspended']);
        }

        // Success resets only the account bucket, never the shared
        // IP bucket: one good login must not clear failures other
        // accounts from the same address accumulated.
        $this->http->recordRateLimitSuccess(RateLimitScope::LoginAccount->value, $accountIdentifier);

        // Revoke any prior session carried by this request before
        // issuing the new one, so a planted or pre-login session
        // token cannot survive authentication (fixation). An
        // absent or invalid cookie is a no-op.
        $priorSessionToken = $this->http->sessionTokenFromRequest($request);
        if ($priorSessionToken !== '' && $this->sessions->find($priorSessionToken) !== null) {
            $this->sessions->destroy($priorSessionToken);
        }

        // Claim restriction is decided before the session exists:
        // an unverified CMS email yields a restricted session that
        // profile pages refuse, while game login itself is never
        // gated. Without a CMS repository (legacy wiring and tests)
        // there is no verified-email state to restrict on, so the
        // session stays unrestricted exactly as before.
        $verified = true;
        if ($this->cmsAccounts !== null) {
            try {
                $record = $this->cmsAccounts->ensureForAccount($account->id, CmsAccountSource::Claim);
                $verified = $record->emailVerifiedAt !== null;
            } catch (Throwable) {
                $verified = false;
            }
        }

        $created = $this->sessions->create(
            $account->id,
            'password',
            $input->rememberMe,
            $clientIp,
            HttpSupport::userAgent($request),
            claimRestricted: !$verified,
        );
        $this->securityEvents->notifyPossibleNewSignIn(
            $account->id,
            $canonicalUsername,
            $clientIp,
            HttpSupport::userAgent($request),
        );
        $this->securityEvents->record(
            $account->id,
            $canonicalUsername,
            SecurityEventType::LoginSuccess,
            'password',
            $this->http->clientIp($request),
            HttpSupport::userAgent($request),
        );
        $successResponse = $this->cookies->apply($response, $created);

        // Browser form posts carry a return path: answer with a
        // redirect to the sanitised local path (cookies still set
        // above) instead of JSON. An unsafe candidate falls back
        // to the safe default inside safeReturnPath(). A claim
        // restricted session cannot open profile pages, so it goes
        // to the claim form instead. Posts without the field keep
        // the JSON answer unchanged.
        if (array_key_exists('return', $values)) {
            $destination = $created->record->claimRestricted
                ? '/auth/claim'
                : HttpSupport::safeReturnPath(HttpSupport::stringValue($values, 'return'));

            return $successResponse
                ->withStatus(303)
                ->withHeader('Location', $destination);
        }

        return HttpSupport::jsonResponse($successResponse, 200, [
            'status' => 'ok',
            'csrf_token' => $created->rawCsrfToken,
        ]);
    }

    public function logout(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $values = $this->http->formValues($request);
        $failure = $this->http->requireCsrf($request, $response, $values);
        if ($failure !== null) {
            return $failure;
        }

        $rawSessionToken = $this->http->sessionTokenFromRequest($request);
        $sessionRecord = $rawSessionToken !== ''
            ? $this->sessions->find($rawSessionToken)
            : null;
        $this->sessions->destroy($rawSessionToken);

        if ($sessionRecord !== null) {
            // SessionRecord::$authMethod is a non-nullable string, so
            // the stored method is always present; the 'password'
            // fallback covers only an empty stored value.
            $authMethod = $sessionRecord->authMethod === ''
                ? 'password'
                : $sessionRecord->authMethod;
            $this->securityEvents->record(
                $sessionRecord->accountId,
                null,
                SecurityEventType::Logout,
                $authMethod,
                $this->http->clientIp($request),
                HttpSupport::userAgent($request),
            );
        }

        // A browser leaves for the sign-in page; an API client keeps
        // the JSON answer.
        $cleared = $this->cookies->clear($response);
        if (str_contains($request->getHeaderLine('Accept'), 'text/html')) {
            return $cleared->withStatus(303)->withHeader('Location', '/auth/login');
        }

        return $this->cookies->clear(HttpSupport::jsonResponse($response, 200, ['status' => 'ok']));
    }

    private static function dummySalt(): string
    {
        return str_repeat("\x5A", Srp6Verifier::SALT_LENGTH);
    }

    private static function dummyVerifier(): string
    {
        return str_repeat("\xC3", Srp6Verifier::VERIFIER_LENGTH);
    }
}
