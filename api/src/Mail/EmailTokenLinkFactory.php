<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Mail;

use Closure;
use InvalidArgumentException;

/**
 * Builds the action URLs embedded in account emails.
 *
 * Pure string building, no I/O: the base URL is a plain value or
 * a callable resolved on each call. The base must be a configured
 * origin, never a request-derived Host value. Only https bases
 * are accepted for any host; http is accepted only for localhost
 * development hosts (localhost, 127.0.0.1 and ::1). The
 * password-reset path matches the existing `/auth/password/reset`
 * route, which reads the token from the `token` query parameter.
 * The verify-email path awaits its route. Raw tokens are
 * URL-encoded here and appear only in the email and the browser
 * address bar, never in application logs written by the handlers.
 */
final class EmailTokenLinkFactory
{
    private const string VERIFY_EMAIL_PATH = '/auth/verify-email';

    private const string PASSWORD_RESET_PATH = '/auth/password/reset';

    /**
     * @var Closure(): string
     */
    private readonly Closure $baseUrlResolver;

    /**
     * @param string|Closure(): string $baseUrl Site origin, with or without a trailing slash.
     */
    public function __construct(string|Closure $baseUrl)
    {
        if (is_string($baseUrl)) {
            $normalizedBaseUrl = self::normalizeBaseUrl($baseUrl);
            $this->baseUrlResolver = static fn (): string => $normalizedBaseUrl;
        } else {
            $this->baseUrlResolver = $baseUrl;
        }
    }

    public function verifyEmailUrl(string $rawToken): string
    {
        return $this->buildUrl(self::VERIFY_EMAIL_PATH, $rawToken);
    }

    public function passwordResetUrl(string $rawToken): string
    {
        return $this->buildUrl(self::PASSWORD_RESET_PATH, $rawToken);
    }

    private function buildUrl(string $path, string $rawToken): string
    {
        self::requireToken($rawToken);

        return self::normalizeBaseUrl(($this->baseUrlResolver)())
            . $path
            . '?token=' . rawurlencode($rawToken);
    }

    private static function requireToken(string $rawToken): void
    {
        if ($rawToken === '' || preg_match('/\s/', $rawToken) === 1) {
            throw new InvalidArgumentException('Token must not be empty or contain whitespace.');
        }
    }

    private static function assertAllowedSchemeAndHost(string $baseUrl): void
    {
        $parts = parse_url($baseUrl);
        if ($parts === false || !isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            throw new InvalidArgumentException('Base URL is invalid.');
        }

        $scheme = strtolower($parts['scheme']);
        if ($scheme === 'https') {
            return;
        }

        $host = strtolower(trim($parts['host'], '[]'));
        if ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            return;
        }

        throw new InvalidArgumentException('Base URL is invalid.');
    }

    private static function normalizeBaseUrl(string $baseUrl): string
    {
        $baseUrl = trim($baseUrl);
        if ($baseUrl === '') {
            throw new InvalidArgumentException('Base URL must not be empty.');
        }

        if (
            preg_match('/\s/', $baseUrl) === 1
            || str_contains($baseUrl, '?')
            || str_contains($baseUrl, '#')
        ) {
            throw new InvalidArgumentException('Base URL is invalid.');
        }

        self::assertAllowedSchemeAndHost($baseUrl);

        return rtrim($baseUrl, '/');
    }
}
