<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Auth\SecurityEventType;
use App\RateLimit\RateLimitScope;
use App\Session\CreatedSession;
use App\Session\SessionService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Response builders shared by the login and registration attempt flow.
 */
final class LoginResponses
{
    public function __construct(
        private readonly HttpSupport $http,
        private readonly SessionService $sessions,
        private readonly LoginSessionCookies $cookies,
        private readonly LoginPageRenderer $pageRenderer,
        private readonly LoginSecurityEvents $securityEvents,
    ) {
    }

    /**
     * @param array<string, mixed> $values
     */
    public function securityCheckFailureResponse(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $values,
        ResponseInterface $failure,
    ): ResponseInterface {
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

    public function rateLimitResponse(
        ResponseInterface $response,
        string $ipIdentifier,
        string $accountIdentifier,
    ): ?ResponseInterface {
        $ipDecision = $this->http->checkRateLimit(RateLimitScope::LoginIp->value, $ipIdentifier);
        $accountDecision = $this->http->checkRateLimit(RateLimitScope::LoginAccount->value, $accountIdentifier);
        if ($ipDecision->allowed && $accountDecision->allowed) {
            return null;
        }

        // Rate-limit-denied attempts are not recorded as security
        // events: an attacker flooding the login endpoint could
        // otherwise fill security_events storage with denied rows
        // before any credential check runs.
        return HttpSupport::rateLimitedResponse(
            $response,
            max($ipDecision->retryAfterSeconds, $accountDecision->retryAfterSeconds),
        );
    }

    public function invalidCredentialsResponse(
        ServerRequestInterface $request,
        ResponseInterface $response,
        string $username,
        string $canonicalUsername,
        ?int $accountId,
        string $ipIdentifier,
        string $accountIdentifier,
    ): ResponseInterface {
        $this->http->recordRateLimitFailure(RateLimitScope::LoginIp->value, $ipIdentifier);
        $this->http->recordRateLimitFailure(RateLimitScope::LoginAccount->value, $accountIdentifier);
        $this->securityEvents->record(
            $accountId,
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

    public function bannedLoginResponse(
        ServerRequestInterface $request,
        ResponseInterface $response,
        int $accountId,
        string $canonicalUsername,
    ): ResponseInterface {
        // A website ban is enforced here as well as on profile pages:
        // otherwise a banned account signs in again and keeps acting
        // through handlers that read the session directly. Checked
        // only after the password verified, so it is not an oracle.
        $this->sessions->destroyAllForAccount($accountId);
        $this->securityEvents->record(
            $accountId,
            $canonicalUsername,
            SecurityEventType::LoginFailure,
            'password',
            $this->http->clientIp($request),
            HttpSupport::userAgent($request),
        );

        return HttpSupport::jsonResponse($response, 403, ['error' => 'account_suspended']);
    }

    /**
     * @param array<string, mixed> $values
     */
    public function loginSuccessResponse(
        ResponseInterface $response,
        array $values,
        CreatedSession $created,
    ): ResponseInterface {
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
}
