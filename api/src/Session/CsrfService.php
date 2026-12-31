<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Session;

use Closure;
use LogicException;

/**
 * CSRF tokens, pre-auth and for live sessions. Before sign-in
 * the pair must match. After sign-in the raw session token must
 * match the hash on the session record. The sync script keeps
 * concurrent first loads from invalidating each other.
 */
final class CsrfService
{
    public const string COOKIE_NAME = '__Host-wow-csrf';

    public const string SESSION_CSRF_COOKIE_NAME = '__Host-wow-session-csrf';

    public const string COOKIE_PATH = '/';

    /**
     * @var Closure(): string
     */
    private readonly Closure $appKeyProvider;

    private static ?string $ephemeralKey = null;

    /**
     * @param Closure(): string $appKeyProvider
     */
    public function __construct(
        Closure $appKeyProvider,
        private readonly bool $requireConfiguredKey = false,
    ) {
        $this->appKeyProvider = $appKeyProvider;
    }

    /**
     * No APP_KEY outside Compose? Random key per process, so a post can
     * hit a worker that never saw its cookie. Local Compose supplies a
     * fixed dev key. Production refuses this fallback outright, thank fuck.
     */
    private function appKey(): string
    {
        $key = ($this->appKeyProvider)();
        if (trim($key) !== '') {
            return $key;
        }

        if ($this->requireConfiguredKey) {
            throw new LogicException('APP_KEY must be configured.');
        }

        return self::$ephemeralKey ??= bin2hex(random_bytes(32));
    }

    public function issuePreAuthToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public function preAuthCookieValue(string $token): string
    {
        return $token . '.' . hash_hmac('sha256', $token, $this->appKey());
    }

    public function verifyPreAuth(?string $cookieValue, ?string $fieldValue): bool
    {
        if ($fieldValue === null || $fieldValue === '') {
            return false;
        }

        $pair = self::parsePreAuthCookie($cookieValue);
        if ($pair === null) {
            return false;
        }

        [$token, $providedMac] = $pair;
        if (!$this->preAuthMacMatches($token, $providedMac)) {
            return false;
        }

        if (self::presentedTokenMatches($token, $fieldValue)) {
            return true;
        }

        return $cookieValue !== null && hash_equals($cookieValue, $fieldValue);
    }

    /**
     * The token inside an existing, intact pre-auth cookie, or null.
     *
     * Pages reuse it instead of minting a new token on every render:
     * one cookie is shared by every tab, so rotating it per page view
     * made an older tab's form fail with a stale-token error.
     */
    public function reusablePreAuthToken(?string $cookieValue): ?string
    {
        $pair = self::parsePreAuthCookie($cookieValue);
        if ($pair === null) {
            return null;
        }

        [$token, $providedMac] = $pair;

        return $this->preAuthMacMatches($token, $providedMac) ? $token : null;
    }

    /**
     * @return array{string, string}|null
     */
    private static function parsePreAuthCookie(?string $cookieValue): ?array
    {
        if ($cookieValue === null || $cookieValue === '') {
            return null;
        }

        $separatorPosition = strrpos($cookieValue, '.');
        if ($separatorPosition === false || $separatorPosition === 0) {
            return null;
        }

        $token = substr($cookieValue, 0, $separatorPosition);
        $providedMac = substr($cookieValue, $separatorPosition + 1);
        if ($token === '' || $providedMac === '') {
            return null;
        }

        return [$token, $providedMac];
    }

    private function preAuthMacMatches(string $token, string $providedMac): bool
    {
        $expectedMac = hash_hmac('sha256', $token, $this->appKey());

        return hash_equals($expectedMac, $providedMac);
    }

    private static function presentedTokenMatches(string $token, string $fieldValue): bool
    {
        return hash_equals($token, $fieldValue);
    }

    public function verifySessionToken(string $storedCsrfHash, ?string $fieldValue): bool
    {
        if ($storedCsrfHash === '' || $fieldValue === null || $fieldValue === '') {
            return false;
        }

        return hash_equals($storedCsrfHash, hash('sha256', $fieldValue));
    }
}
