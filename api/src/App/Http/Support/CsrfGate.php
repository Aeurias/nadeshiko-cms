<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http\Support;

use App\App\Http\HttpSupport;
use App\Session\CsrfService;
use App\Session\SessionService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * CSRF gate for the auth handlers: a live session token must match
 * its hash, else (only with no live session) the pre-auth pair must.
 * Signed-in pages render the session CSRF token, so the pre-auth
 * fallback never applies to an authenticated request.
 *
 * Owns the session cookie read as well as the cookie parsing both
 * branches share, so session token extraction stays with the gate
 * that consumes it. Failure responses go through
 * HttpSupport::jsonResponse so the JSON shape never drifts.
 */
final class CsrfGate
{
    public function __construct(
        private readonly CsrfService $csrf,
        private readonly SessionService $sessions,
    ) {
    }

    /**
     * Returns a 400 response when CSRF fails, otherwise null: a live
     * session token must match its hash, else the pre-auth pair must.
     *
     * @param array<string, mixed> $values
     */
    public function requireCsrf(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $values,
    ): ?ResponseInterface {
        if (!$this->csrfPassed($request, $values)) {
            return HttpSupport::jsonResponse($response, 400, ['error' => 'csrf_failed']);
        }

        return null;
    }

    public function sessionTokenFromRequest(ServerRequestInterface $request): string
    {
        return $this->cookieValueFromRequest($request, SessionService::COOKIE_NAME) ?? '';
    }

    public function sessionCsrfTokenFromRequest(ServerRequestInterface $request): string
    {
        return $this->cookieValueFromRequest($request, CsrfService::SESSION_CSRF_COOKIE_NAME) ?? '';
    }

    /**
     * @param array<string, mixed> $values
     */
    private function csrfPassed(ServerRequestInterface $request, array $values): bool
    {
        $fieldValue = FormValues::stringValue($values, '_csrf');
        if ($fieldValue === '') {
            $fieldValue = FormValues::stringValue($values, 'csrf_token');
        }

        $sessionToken = $this->sessionTokenFromRequest($request);
        if ($sessionToken !== '') {
            $record = $this->sessions->find($sessionToken);
            if ($record !== null) {
                if ($record->csrfTokenHash === null
                    || !$this->csrf->verifySessionToken($record->csrfTokenHash, $fieldValue)) {
                    return false;
                }

                // Validated session use slides the idle expiry
                // once per request. touch() preserves the CSRF
                // hash just verified and caps at absolute expiry.
                return $this->sessions->touch($sessionToken) !== null;
            }
        }

        return $this->csrf->verifyPreAuth(
            $this->cookieValueFromRequest($request, CsrfService::COOKIE_NAME),
            $fieldValue,
        );
    }

    private function cookieValueFromRequest(ServerRequestInterface $request, string $name): ?string
    {
        $cookie = $request->getCookieParams()[$name] ?? null;
        if (is_string($cookie) && $cookie !== '') {
            return $cookie;
        }

        foreach (explode(';', $request->getHeaderLine('Cookie')) as $part) {
            $pair = explode('=', trim($part), 2);
            if (count($pair) === 2 && trim($pair[0]) === $name && trim($pair[1]) !== '') {
                return trim($pair[1]);
            }
        }

        return null;
    }
}
