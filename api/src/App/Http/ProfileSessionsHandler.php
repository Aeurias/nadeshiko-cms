<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Auth\AccountRepositoryInterface;
use App\Auth\AdminAccountRepositoryInterface;
use App\Auth\Srp6Verifier;
use App\RateLimit\RateLimitScope;
use App\Session\SessionRecord;
use App\Session\SessionRepositoryInterface;
use App\Session\SessionService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Profile landing page, signed-in devices page and revoke actions.
 *
 * The landing page lists the profile pages behind the same
 * signed-in gate as the rest. The sessions page lists the
 * account's live sessions and marks the current one. Revoking
 * needs a valid session CSRF token, never Turnstile, and then a
 * fresh step-up: a stepUpAt within 300 seconds, or a correct
 * current_password verified against the game account in this
 * request (which then marks the step-up). Without either,
 * revoking answers 403 step_up_required. A hash that is
 * missing, foreign or the current session all answer the same
 * 404, so the page is no oracle for which session hashes exist.
 */
final class ProfileSessionsHandler
{
    private const int STEP_UP_WINDOW_SECONDS = 300;

    private const array HTML_ERROR_MESSAGES = [
        'csrf_failed' => 'This page has gone stale. Reload the page, then try again.',
        'session_not_found' => 'That session could not be found. It may already be signed out.',
        'step_up_required' => 'Enter your current password, then try again.',
    ];

    public function __construct(
        private readonly SessionService $sessions,
        private readonly SessionRepositoryInterface $sessionRepository,
        private readonly HttpSupport $http,
        private readonly AuthPageRenderer $pages,
        private readonly ProfileSessionResolver $resolver,
        private readonly ?AccountRepositoryInterface $accounts = null,
        private readonly ?AdminAccountRepositoryInterface $adminAccounts = null,
    ) {
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $current = $this->resolver->resolve($request);
        if ($current === null) {
            return $this->authenticationRequired($response);
        }

        $isAdmin = $this->adminAccounts?->isAdmin($current->accountId) ?? false;

        return $this->pages->renderPublicPage($request, $response, 'profile/index.twig', [
            'is_admin' => $isAdmin,
        ]);
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $current = $this->resolver->resolve($request);
        if ($current === null) {
            return $this->authenticationRequired($response);
        }

        $sessions = [];
        foreach ($this->sessionRepository->listForAccount($current->accountId, 50) as $record) {
            $isCurrent = hash_equals($current->tokenHash, $record->tokenHash);
            $session = [
                'created_at' => ProfileSessionSupport::formatUtc($record->createdAt),
                'last_seen_at' => ProfileSessionSupport::formatUtc($record->lastActivityAt),
                'ip_address' => $record->ipAddress,
                'user_agent' => $record->userAgent,
                'is_current' => $isCurrent,
            ];
            if (!$isCurrent) {
                $session['session_token_hash'] = $record->tokenHash;
            }
            $sessions[] = $session;
        }

        $errorCode = $request->getQueryParams()['error'] ?? '';
        $error = is_string($errorCode) ? (self::HTML_ERROR_MESSAGES[$errorCode] ?? '') : '';

        return $this->pages->renderPublicPage($request, $response, 'profile/sessions.twig', [
            'sessions' => $sessions,
            'csrf_token' => ProfileSessionSupport::csrfTokenFromRequest($request),
            'error' => $error,
        ]);
    }

    public function revoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $current = $this->resolver->resolve($request);
        if ($current === null) {
            return $this->authenticationRequired($response);
        }

        $values = $this->http->formValues($request);
        $failure = $this->http->requireCsrf($request, $response, $values);
        if ($failure !== null) {
            return $this->formFailure($request, $response, $failure, 'csrf_failed');
        }

        $stepUpFailure = $this->requireStepUp($request, $response, $current, $values);
        if ($stepUpFailure !== null) {
            return $this->formFailure($request, $response, $stepUpFailure, 'step_up_required');
        }

        $targetHash = HttpSupport::stringValue($values, 'session_token_hash');
        $target = $targetHash === ''
            ? null
            : $this->sessionRepository->findByTokenHash($targetHash);
        if ($target === null
            || $target->accountId !== $current->accountId
            || hash_equals($current->tokenHash, $target->tokenHash)) {
            return $this->formAnswer(
                $request,
                $response,
                404,
                ['error' => 'session_not_found'],
                'session_not_found',
            );
        }

        // The form carries only the stored hash. SessionService::destroy()
        // hashes a raw token, so deletion goes to the repository by hash.
        $this->sessionRepository->deleteByTokenHash($target->tokenHash);

        return $this->formAnswer($request, $response, 200, ['status' => 'ok']);
    }

    public function revokeOthers(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $current = $this->resolver->resolve($request);
        if ($current === null) {
            return $this->authenticationRequired($response);
        }

        $values = $this->http->formValues($request);
        $failure = $this->http->requireCsrf($request, $response, $values);
        if ($failure !== null) {
            return $this->formFailure($request, $response, $failure, 'csrf_failed');
        }

        $stepUpFailure = $this->requireStepUp($request, $response, $current, $values);
        if ($stepUpFailure !== null) {
            return $this->formFailure($request, $response, $stepUpFailure, 'step_up_required');
        }

        $this->sessions->destroyAllForAccount(
            $current->accountId,
            $this->http->sessionTokenFromRequest($request),
        );

        return $this->formAnswer($request, $response, 200, ['status' => 'ok']);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function requireStepUp(
        ServerRequestInterface $request,
        ResponseInterface $response,
        SessionRecord $current,
        array $values,
    ): ?ResponseInterface {
        if ($this->hasFreshStepUp($current)) {
            return null;
        }

        $limiterIdentifier = (string) $current->accountId;
        $decision = $this->http->checkRateLimit(RateLimitScope::PasswordChange->value, $limiterIdentifier);
        if (!$decision->allowed) {
            return HttpSupport::rateLimitedResponse($response, $decision->retryAfterSeconds);
        }

        $password = HttpSupport::stringValue($values, 'current_password');
        if ($this->accounts !== null && $password !== '' && $this->passwordVerifies($current, $password)) {
            $this->http->recordRateLimitSuccess(RateLimitScope::PasswordChange->value, $limiterIdentifier);
            $this->sessions->markStepUp($this->http->sessionTokenFromRequest($request));

            return null;
        }

        if ($password !== '') {
            $this->http->recordRateLimitFailure(RateLimitScope::PasswordChange->value, $limiterIdentifier);
        }

        return HttpSupport::jsonResponse($response, 403, ['error' => 'step_up_required']);
    }

    private function hasFreshStepUp(SessionRecord $current): bool
    {
        if ($current->stepUpAt === null) {
            return false;
        }

        // The resolver just touched the session, so lastActivityAt
        // is the request instant on the session clock. Measuring
        // the step-up age against it keeps the fake-clock tests
        // and production on the same clock.
        $ageSeconds = $current->lastActivityAt->getTimestamp() - $current->stepUpAt->getTimestamp();

        return $ageSeconds >= 0 && $ageSeconds <= self::STEP_UP_WINDOW_SECONDS;
    }

    private function passwordVerifies(SessionRecord $current, string $password): bool
    {
        if ($this->accounts === null) {
            return false;
        }

        $account = $this->accounts->findById($current->accountId);
        if ($account === null) {
            return false;
        }

        $canonicalUsername = Srp6Verifier::asciiUpperOnlyLatin($account->username);

        return Srp6Verifier::verify($canonicalUsername, $password, $account->salt, $account->verifier);
    }

    /**
     * Native form posts cannot read a JSON answer. Browser
     * navigation sends Accept: text/html, so those requests get a
     * 303 back to the page with an error code the page turns into
     * a message. API clients keep the JSON answer.
     *
     * @param array<string, mixed> $payload
     */
    private function formAnswer(
        ServerRequestInterface $request,
        ResponseInterface $response,
        int $status,
        array $payload,
        ?string $errorCode = null,
    ): ResponseInterface {
        if (!str_contains($request->getHeaderLine('Accept'), 'text/html')) {
            return HttpSupport::jsonResponse($response, $status, $payload);
        }

        return $this->redirectToSessions($response, $errorCode);
    }

    private function formFailure(
        ServerRequestInterface $request,
        ResponseInterface $response,
        ResponseInterface $failure,
        string $errorCode,
    ): ResponseInterface {
        if (!str_contains($request->getHeaderLine('Accept'), 'text/html')) {
            return $failure;
        }

        return $this->redirectToSessions($response, $errorCode);
    }

    private function redirectToSessions(ResponseInterface $response, ?string $errorCode = null): ResponseInterface
    {
        $location = '/profile/sessions';
        if ($errorCode !== null) {
            $location .= '?error=' . rawurlencode($errorCode);
        }

        return $response->withStatus(303)->withHeader('Location', $location);
    }

    private function authenticationRequired(ResponseInterface $response): ResponseInterface
    {
        return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
    }

}
