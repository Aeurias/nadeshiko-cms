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

    private readonly LoginResponses $responses;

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
        $this->responses = new LoginResponses($http, $sessions, $this->cookies, $this->pageRenderer, $this->securityEvents);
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
            return $this->responses->securityCheckFailureResponse($request, $response, $values, $failure);
        }

        $input = LoginFormValues::from($values);
        $username = $input->username;
        $clientIp = $this->http->clientIp($request);
        $ipIdentifier = HttpSupport::rateLimitIpIdentifier($clientIp);
        $accountIdentifier = HttpSupport::rateLimitAccountIdentifier($username);
        $rateLimited = $this->responses->rateLimitResponse($response, $ipIdentifier, $accountIdentifier);
        if ($rateLimited !== null) {
            return $rateLimited;
        }

        $canonicalUsername = Srp6Verifier::asciiUpperOnlyLatin($username);
        $account = $this->accounts->findByUsername($canonicalUsername);
        $salt = $account === null ? self::dummySalt() : $account->salt;
        $expectedVerifier = $account === null ? self::dummyVerifier() : $account->verifier;
        $passwordOk = Srp6Verifier::verify($canonicalUsername, $input->password, $salt, $expectedVerifier);
        if ($account === null || !$passwordOk) {
            return $this->responses->invalidCredentialsResponse(
                $request,
                $response,
                $username,
                $canonicalUsername,
                $account?->id,
                $ipIdentifier,
                $accountIdentifier,
            );
        }

        if ($this->isWebsiteBanned($account->id)) {
            return $this->responses->bannedLoginResponse($request, $response, $account->id, $canonicalUsername);
        }

        // Success resets only the account bucket, never the shared
        // IP bucket: one good login must not clear failures other
        // accounts from the same address accumulated.
        $this->http->recordRateLimitSuccess(RateLimitScope::LoginAccount->value, $accountIdentifier);
        $this->destroyPriorSession($request);
        $verified = $this->claimVerified($account->id);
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

        return $this->responses->loginSuccessResponse($response, $values, $created);
    }

    private function isWebsiteBanned(int $accountId): bool
    {
        if ($this->websiteBans === null) {
            return false;
        }

        return $this->websiteBans->isBanned($accountId, new DateTimeImmutable('now', new DateTimeZone('UTC')));
    }

    private function destroyPriorSession(ServerRequestInterface $request): void
    {
        // Revoke any prior session carried by this request before
        // issuing the new one, so a planted or pre-login session
        // token cannot survive authentication (fixation). An
        // absent or invalid cookie is a no-op.
        $priorSessionToken = $this->http->sessionTokenFromRequest($request);
        if ($priorSessionToken !== '' && $this->sessions->find($priorSessionToken) !== null) {
            $this->sessions->destroy($priorSessionToken);
        }
    }

    private function claimVerified(int $accountId): bool
    {
        // Claim restriction is decided before the session exists:
        // an unverified CMS email yields a restricted session that
        // profile pages refuse, while game login itself is never
        // gated. Without a CMS repository (legacy wiring and tests)
        // there is no verified-email state to restrict on, so the
        // session stays unrestricted exactly as before.
        if ($this->cmsAccounts === null) {
            return true;
        }

        try {
            $record = $this->cmsAccounts->ensureForAccount($accountId, CmsAccountSource::Claim);
            return $record->emailVerifiedAt !== null;
        } catch (Throwable) {
            return false;
        }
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
