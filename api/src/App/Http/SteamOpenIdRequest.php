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
 * Normalises the OpenID 2.0 fields Steam posts back.
 *
 * Both `openid.foo` and the `openid_foo` spelling arrive in
 * practice, and parse_str turns dots into underscores, so the
 * query params and the raw query string are both read and every
 * recognised field is stored under its canonical `openid.*`
 * name. Unrelated parameters are dropped.
 */
final class SteamOpenIdRequest
{
    /**
     * @return array<string, string>
     */
    public static function params(ServerRequestInterface $request): array
    {
        $params = [];
        foreach ($request->getQueryParams() as $key => $value) {
            if (!is_string($key) || !is_string($value)) {
                continue;
            }

            $fieldName = self::normalisedKey($key);
            if ($fieldName !== null) {
                $params[$fieldName] = $value;
            }
        }

        // parse_str turns the dots in openid.* names into
        // underscores, so the raw query string is read as
        // well: it keeps openid.claimed_id and friends intact
        // however the request was built.
        $rawQuery = $request->getUri()->getQuery();
        if ($rawQuery !== '') {
            foreach (explode('&', $rawQuery) as $pair) {
                if ($pair === '') {
                    continue;
                }

                $parts = explode('=', $pair, 2);
                $fieldName = self::normalisedKey(urldecode($parts[0]));
                if ($fieldName !== null) {
                    $params[$fieldName] = urldecode($parts[1] ?? '');
                }
            }
        }

        return $params;
    }

    private static function normalisedKey(string $key): ?string
    {
        if (str_starts_with($key, 'openid.')) {
            return $key;
        }

        if (str_starts_with($key, 'openid_')) {
            return 'openid.' . substr($key, strlen('openid_'));
        }

        return null;
    }
}
