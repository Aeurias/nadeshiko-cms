<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Session;

/**
 * Cookie parameters for the opaque session cookie.
 *
 * The __Host- prefix demands Secure, no Domain attribute, and Path=/.
 */
final class SessionCookieParameters
{
    public const string COOKIE_NAME = '__Host-wow-session';
    public const string COOKIE_PATH = '/';
    public const string COOKIE_SAME_SITE = 'Lax';

    /**
     * Cookie parameters for issuing the session cookie.
     *
     * @return array{name: string, value: string, expires: int, path: string, domain: null, secure: true, httponly: true, samesite: string}
     */
    public function forToken(string $rawToken, SessionRecord $record): array
    {
        return [
            'name' => self::COOKIE_NAME,
            'value' => $rawToken,
            'expires' => $record->absoluteExpiresAt->getTimestamp(),
            'path' => self::COOKIE_PATH,
            'domain' => null,
            'secure' => true,
            'httponly' => true,
            'samesite' => self::COOKIE_SAME_SITE,
        ];
    }

    /**
     * Cookie parameters for clearing the session cookie on logout.
     *
     * @return array{name: string, value: string, expires: int, path: string, domain: null, secure: true, httponly: true, samesite: string}
     */
    public function expired(): array
    {
        return [
            'name' => self::COOKIE_NAME,
            'value' => '',
            'expires' => 1,
            'path' => self::COOKIE_PATH,
            'domain' => null,
            'secure' => true,
            'httponly' => true,
            'samesite' => self::COOKIE_SAME_SITE,
        ];
    }
}
