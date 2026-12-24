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
 * CSRF tokens for pre-auth pages and for live sessions.
 *
 * Before sign-in there is no session yet, so the login, register,
 * forgot and reset pages issue a random pre-auth token: the signed
 * token goes in the form field and in the __Host-wow-csrf cookie. A
 * forged cross-site post cannot read either value, so it cannot
 * pair a valid field with a valid cookie. The field token is
 * verified from its own signature, so a pair minted by a concurrent
 * first load still works after the other response's cookie wins.
 * After sign-in the session record holds the SHA-256 hash of its
 * CSRF token, and posts carrying the session cookie must present
 * that raw token.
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
     * The configured app key, or a per-process ephemeral key when none is
     * configured. An empty key would make pre-auth cookie HMACs forgeable,
     * so local development gets a random key that dies with the process;
     * production deployments must set a strong APP_KEY. When a configured
     * key is required (production wiring), an empty key fails closed
     * instead of silently selecting the ephemeral fallback.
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

        $fieldPair = self::parsePreAuthCookie($fieldValue);
        if ($fieldPair === null) {
            return false;
        }

        return $this->preAuthMacMatches($fieldPair[0], $fieldPair[1]);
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
