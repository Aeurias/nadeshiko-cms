<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Reads one cookie value from a request.
 *
 * Parsed cookie parameters win; the raw Cookie header is the
 * fallback for requests that carry no parsed parameters.
 */
final class RequestCookies
{
    public static function value(ServerRequestInterface $request, string $name): ?string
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
