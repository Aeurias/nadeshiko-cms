<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Session\CreatedSession;
use App\Session\CsrfService;
use App\Session\SessionService;
use Psr\Http\Message\ResponseInterface;

/**
 * Cookie headers for the login and logout answers.
 *
 * A successful login sets the session cookie, expires the pre-auth
 * cookie, and delivers the raw session CSRF token exactly once so
 * signed-in POST forms can pass the session branch. Logout expires
 * both the session and the session CSRF cookies.
 */
final class LoginSessionCookies
{
    public function __construct(
        private readonly SessionService $sessions,
    ) {
    }

    public function apply(ResponseInterface $response, CreatedSession $created): ResponseInterface
    {
        $parameters = $this->sessions->cookieParametersFor($created->rawToken, $created->record);

        return $response
            ->withHeader('Set-Cookie', HttpSupport::cookieHeader($parameters))
            ->withAddedHeader('Set-Cookie', HttpSupport::expiredPreAuthCookieHeader())
            ->withAddedHeader('Set-Cookie', self::sessionCsrfCookieHeader(
                $created->rawCsrfToken,
                $created->record->absoluteExpiresAt->getTimestamp(),
            ));
    }

    public function clear(ResponseInterface $response): ResponseInterface
    {
        return $response
            ->withHeader('Set-Cookie', HttpSupport::cookieHeader($this->sessions->expiredCookieParameters()))
            ->withAddedHeader(
                'Set-Cookie',
                CsrfService::SESSION_CSRF_COOKIE_NAME . '='
                    . '; Expires=Thu, 01 Jan 1970 00:00:00 GMT'
                    . '; Path=' . CsrfService::COOKIE_PATH . '; Secure; HttpOnly; SameSite=Lax',
            );
    }

    public static function sessionCsrfCookieHeader(string $rawToken, int $expiresAt): string
    {
        return HttpSupport::cookieHeader([
            'name' => CsrfService::SESSION_CSRF_COOKIE_NAME,
            'value' => $rawToken,
            'expires' => $expiresAt,
            'path' => CsrfService::COOKIE_PATH,
            'domain' => null,
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}
