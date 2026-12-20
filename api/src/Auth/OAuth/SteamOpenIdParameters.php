<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth\OAuth;

/**
 * Reads Steam's OpenID assertion fields.
 *
 * PHP turns dots in openid.* query names into underscores, so every
 * accepted key is mapped back to its openid.* name before the
 * assertion is verified. Only string and integer values survive:
 * anything else in the query is ignored.
 */
final class SteamOpenIdParameters
{
    /**
     * @var list<string>
     */
    private const array OPENID_FIELD_NAMES = [
        'ns',
        'mode',
        'op_endpoint',
        'claimed_id',
        'identity',
        'return_to',
        'response_nonce',
        'assoc_handle',
        'signed',
        'sig',
        'realm',
    ];

    /**
     * @param array<string, mixed> $params
     * @return array<string, string>
     */
    public static function normalise(array $params): array
    {
        $fields = [];
        foreach ($params as $key => $value) {
            $fieldName = self::normalisedFieldName($key);
            if ($fieldName === null) {
                continue;
            }

            if (is_string($value)) {
                $fields[$fieldName] = $value;
            } elseif (is_int($value)) {
                $fields[$fieldName] = (string) $value;
            }
        }

        return $fields;
    }

    public static function steamIdFromClaimedId(string $claimedId): ?string
    {
        if (preg_match('/\Ahttps:\/\/steamcommunity\.com\/openid\/id\/(\d{17})\z/', $claimedId, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    public static function responseIsValid(string $body): bool
    {
        $lines = preg_split('/\r\n|\n|\r/', $body);
        if ($lines === false) {
            return false;
        }

        foreach ($lines as $line) {
            $pair = explode(':', trim($line), 2);
            if (count($pair) === 2 && $pair[0] === 'is_valid') {
                return trim($pair[1]) === 'true';
            }
        }

        return false;
    }

    private static function normalisedFieldName(string $key): ?string
    {
        if (str_starts_with($key, 'openid.')) {
            return $key;
        }

        if (str_starts_with($key, 'openid_')) {
            return 'openid.' . substr($key, strlen('openid_'));
        }

        if (in_array($key, self::OPENID_FIELD_NAMES, true)) {
            return 'openid.' . $key;
        }

        return null;
    }
}
