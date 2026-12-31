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
use App\Auth\Passkey\PasskeyCredentialRepositoryInterface;
use App\Auth\Passkey\PasskeyService;
use App\Auth\Passkey\PasskeyVerificationException;
use App\Auth\SecurityEventRepositoryInterface;
use App\Auth\Srp6Verifier;
use App\Auth\WebsiteBanRepositoryInterface;
use App\Session\CsrfService;
use App\Session\SessionService;
use Closure;
use DateTimeImmutable;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Passkey registration, sign-in and credential management.
 *
 * Management actions resolve the session from its cookie through
 * PasskeyManagementGate, which enforces the gate order session,
 * then step-up, then CSRF. Options objects are serialised by
 * PasskeyOptionsSerializer, sign-in completion is delegated to
 * PasskeySignIn, and security events go through
 * PasskeySecurityEvents, all best-effort.
 *
 * There is deliberately no last-credential guard on revoke: the
 * game password always remains as the root credential and passkeys
 * are only an additional sign-in factor for this site, so removing
 * the last passkey can never lock the account out. Full
 * finish-ceremony success (real attestation/assertion against an
 * authenticator) is UNVERIFIED until the browser pass with a
 * virtual authenticator; the rejection paths and the management
 * actions are covered by PasskeyHandlerTest.
 */
final class PasskeyHandler
{
    public const int STEP_UP_MAX_AGE_SECONDS = 300;

    private readonly PasskeyOptionsSerializer $options;

    private readonly PasskeyManagementGate $gate;

    private readonly PasskeyAuthRateLimitGate $rateLimit;

    private readonly PasskeySecurityEvents $events;

    private readonly PasskeySignIn $signIn;

    private readonly PasskeyCredentialList $credentialList;

    /**
     * @param null|Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private readonly SessionService $sessions,
        private readonly HttpSupport $http,
        private readonly AuthPageRenderer $pages,
        private readonly PasskeyService $passkeys,
        private readonly PasskeyCredentialRepositoryInterface $credentials,
        private readonly AccountRepositoryInterface $accounts,
        private readonly ?SecurityEventRepositoryInterface $securityEvents = null,
        private readonly ?CmsAccountRepositoryInterface $cmsAccounts = null,
        ?Closure $clock = null,
        private readonly ?WebsiteBanRepositoryInterface $websiteBans = null,
    ) {
        $clock ??= static fn (): DateTimeImmutable => new DateTimeImmutable();

        $this->options = new PasskeyOptionsSerializer();
        $this->gate = new PasskeyManagementGate(
            $this->sessions,
            $this->http,
            $clock,
            self::STEP_UP_MAX_AGE_SECONDS,
            $this->websiteBans,
        );
        $this->rateLimit = new PasskeyAuthRateLimitGate($this->http);
        $this->events = new PasskeySecurityEvents($this->securityEvents, $this->accounts);
        $this->signIn = new PasskeySignIn(
            $this->sessions,
            $this->http,
            $this->events,
            $this->cmsAccounts,
            $this->websiteBans,
        );
        $this->credentialList = new PasskeyCredentialList($this->credentials);
    }

    public function registrationOptions(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $gated = $this->gate->requireSessionAndCsrf($request, $response);
        if ($gated instanceof ResponseInterface) {
            return $gated;
        }

        $account = $this->accounts->findById($gated['session']->accountId);
        if ($account === null) {
            return $this->gate->authenticationRequired($response);
        }

        $options = $this->passkeys->registrationOptions($gated['session']->accountId, $account->username);

        return HttpSupport::jsonResponse($response, 200, $this->options->payload($options));
    }

    public function registrationFinish(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $gated = $this->gate->requireSessionAndCsrf($request, $response);
        if ($gated instanceof ResponseInterface) {
            return $gated;
        }

        $account = $this->accounts->findById($gated['session']->accountId);
        if ($account === null) {
            return $this->gate->authenticationRequired($response);
        }

        // The browser sends the credential JSON with the CSRF
        // token as a sibling field; the service must only ever
        // see the credential payload itself.
        $values = $gated['values'];
        unset($values['_csrf']);

        try {
            $this->passkeys->registrationFinish($gated['session']->accountId, $account->username, $values);
        } catch (PasskeyVerificationException) {
            return HttpSupport::jsonResponse($response, 400, ['error' => 'passkey_verification_failed']);
        }

        $this->events->recordRegistration(
            $gated['session']->accountId,
            Srp6Verifier::asciiUpperOnlyLatin($account->username),
            $this->http->clientIp($request),
            HttpSupport::userAgent($request),
        );

        return HttpSupport::jsonResponse($response, 200, ['status' => 'ok']);
    }

    public function authenticationOptions(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $values = $this->http->formValues($request);
        $failure = $this->http->requireCsrf($request, $response, $values);
        if ($failure !== null) {
            return $failure;
        }

        $limited = $this->rateLimit->blocked($request, $response);
        if ($limited !== null) {
            return $limited;
        }

        $options = $this->passkeys->authenticationOptions();

        return HttpSupport::jsonResponse($response, 200, $this->options->payload($options));
    }

    public function authenticationFinish(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $values = $this->http->formValues($request);
        $failure = $this->http->requireCsrf($request, $response, $values);
        if ($failure !== null) {
            return $failure;
        }
        unset($values['_csrf']);

        $limited = $this->rateLimit->blocked($request, $response);
        if ($limited !== null) {
            return $limited;
        }

        try {
            $accountId = $this->passkeys->authenticationFinish($values);
        } catch (PasskeyVerificationException) {
            $this->rateLimit->recordFailure($request);
            $this->events->recordLoginFailure(
                $this->http->clientIp($request),
                HttpSupport::userAgent($request),
            );

            return HttpSupport::jsonResponse($response, 400, ['error' => 'passkey_verification_failed']);
        }

        $this->rateLimit->recordSuccess($request);

        return $this->signIn->complete($accountId, $request, $response);
    }

    public function credentials(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $session = $this->gate->requireSession($request, $response);
        if ($session instanceof ResponseInterface) {
            return $session;
        }

        return $this->pages->renderPublicPage($request, $response, 'passkey/manage.twig', [
            'credentials' => $this->credentialList->forAccount($session->accountId),
            'csrf_token' => RequestCookies::value($request, CsrfService::SESSION_CSRF_COOKIE_NAME) ?? '',
        ]);
    }

    public function rename(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $gated = $this->gate->requireSessionAndCsrf($request, $response);
        if ($gated instanceof ResponseInterface) {
            return $gated;
        }

        $name = PasskeyFormInput::credentialName($gated['values']);
        if ($name === null) {
            return HttpSupport::jsonResponse($response, 400, ['error' => 'invalid_name']);
        }

        $renamed = $this->credentials->rename(
            PasskeyFormInput::credentialId($gated['values']),
            $gated['session']->accountId,
            $name,
        );
        if (!$renamed) {
            return HttpSupport::jsonResponse($response, 404, ['error' => 'credential_not_found']);
        }

        return HttpSupport::jsonResponse($response, 200, ['status' => 'ok']);
    }

    public function revoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $gated = $this->gate->requireSessionAndCsrf($request, $response);
        if ($gated instanceof ResponseInterface) {
            return $gated;
        }

        $deleted = $this->credentials->delete(
            PasskeyFormInput::credentialId($gated['values']),
            $gated['session']->accountId,
        );
        if (!$deleted) {
            return HttpSupport::jsonResponse($response, 404, ['error' => 'credential_not_found']);
        }

        return HttpSupport::jsonResponse($response, 200, ['status' => 'ok']);
    }
}
