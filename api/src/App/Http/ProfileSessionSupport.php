<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Session\CsrfService;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Small helpers shared by the profile pages.
 */
final class ProfileSessionSupport
{
    /**
     * The session CSRF token from its cookie, or '' when absent.
     * Reads the parsed cookie params first, then the raw header.
     */
    public static function csrfTokenFromRequest(ServerRequestInterface $request): string
    {
        $value = $request->getCookieParams()[CsrfService::SESSION_CSRF_COOKIE_NAME] ?? null;
        if (is_string($value) && $value !== '') {
            return $value;
        }

        foreach (explode(';', $request->getHeaderLine('Cookie')) as $part) {
            $pair = explode('=', trim($part), 2);
            if (count($pair) === 2
                && trim($pair[0]) === CsrfService::SESSION_CSRF_COOKIE_NAME
                && trim($pair[1]) !== '') {
                return trim($pair[1]);
            }
        }

        return '';
    }

    /**
     * A stored UTC timestamp in the page's display form.
     */
    public static function formatUtc(DateTimeImmutable $timestamp): string
    {
        return $timestamp->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s') . ' UTC';
    }
}
