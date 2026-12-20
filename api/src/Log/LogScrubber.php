<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Log;

/**
 * Best-effort denylist scrubbing for log-bound strings and arrays.
 *
 * This is defence in depth, not a licence to log secrets: callers
 * must never write passwords, tokens, salts, verifiers or session
 * values to a log in the first place. Scrubbing only narrows the
 * damage when a secret lands in log-bound data by accident.
 *
 * Rules, in order:
 *
 * - Explicit secret values supplied by the caller (8 or more
 *   characters) are replaced wherever they appear as substrings.
 * - `Authorization` headers lose their scheme and credential, and
 *   standalone `Bearer` credentials lose the token that follows.
 * - Assignments for denylisted keys lose their value: `key=value`,
 *   `key: value`, `key => value` and JSON `"key":"value"` shapes,
 *   where the key contains password, passwd, secret, token,
 *   verifier, salt, cookie, authorization, api_key, apikey or
 *   api-key (case-insensitive). A quoted value is matched as one
 *   unit, spaces included. This also covers signed URLs, whose
 *   credentials ride in `token=...` query parameters.
 * - A long hex value (32 or more hex digits) directly after a
 *   denylisted word loses that value too.
 * - In arrays, any string key containing a denylisted part loses
 *   its whole value, whatever type that value has. Remaining
 *   string values are scrubbed as text, recursively.
 *
 * The stance is deliberately conservative and false negatives are
 * expected: a secret written in prose with no denylisted key name
 * (for example `the password is hunter2`), a split or encoded
 * secret, and a short secret below the explicit-value floor all
 * pass through. Bare long hex and base64-looking text with no
 * denylisted context are left alone, so request ids and content
 * hashes in ordinary logs survive. Pass known secret values
 * through $extraSecrets when the surrounding shape is unknown.
 *
 * LogMailer is excluded by design: it is a development-only
 * mailer that refuses to run when APP_ENV is production, and its
 * one job is showing the developer the full mail body, live
 * token links included, so mailbox debugging stays possible
 * locally. Scrubbing those bodies would remove the exact thing
 * the tool exists to show and would imply a production safety
 * it must never have. Treat the LogMailer log file itself as
 * secret-bearing.
 */
final class LogScrubber
{
    private const string REDACTED = '[redacted]';

    /**
     * @var list<string>
     */
    private const array SENSITIVE_KEY_PARTS = [
        'password',
        'passwd',
        'secret',
        'token',
        'verifier',
        'salt',
        'cookie',
        'authorization',
        'api_key',
        'apikey',
        'api-key',
    ];

    private const string SENSITIVE_KEY_PATTERN = '(?:password|passwd|secret|token|verifier|salt|cookie|authorization|api[_-]?key)';

    /**
     * @param array<mixed> $extraSecrets Known secret values to remove,
     *                                   each at least 8 characters long.
     */
    public static function scrubString(string $text, array $extraSecrets = []): string
    {
        $scrubbed = self::replaceExtraSecrets($text, $extraSecrets);
        $scrubbed = self::replace(
            '~(\bauthorization\b["\']?\s*[:=]\s*)(?:(?:bearer|basic|token)\s+)?[^\s"\',;\]\)\}>&\[]+~i',
            '$1' . self::REDACTED,
            $scrubbed,
        );
        $scrubbed = self::replace('~\bBearer\s+[A-Za-z0-9\-._\~+/=]+~i', 'Bearer ' . self::REDACTED, $scrubbed);
        $scrubbed = self::replaceAssignmentValues($scrubbed);
        $scrubbed = self::replace('~(\b[A-Za-z0-9_\-]*' . self::SENSITIVE_KEY_PATTERN . '[A-Za-z0-9_\-]*)\s+([0-9a-fA-F]{32,})\b~i', '$1 ' . self::REDACTED, $scrubbed);

        return $scrubbed;
    }

    /**
     * @param array<string|int, mixed> $data
     * @param array<mixed> $extraSecrets Known secret values to remove,
     *                                   each at least 8 characters long.
     * @return array<string|int, mixed>
     */
    public static function scrubArray(array $data, array $extraSecrets = []): array
    {
        $scrubbed = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && self::isSensitiveKey($key)) {
                $scrubbed[$key] = self::REDACTED;
                continue;
            }

            if (is_array($value)) {
                $scrubbed[$key] = self::scrubArray($value, $extraSecrets);
            } elseif (is_string($value)) {
                $scrubbed[$key] = self::scrubString($value, $extraSecrets);
            } else {
                $scrubbed[$key] = $value;
            }
        }

        return $scrubbed;
    }

    private static function replaceAssignmentValues(string $text): string
    {
        $pattern = '~(?<prefix>["\']?[A-Za-z0-9_.\-]*?' . self::SENSITIVE_KEY_PATTERN
            . '[A-Za-z0-9_.\-]*["\']?\s*(?:=|=>|:)\s*)(?<quote>["\']?)'
            . '(?<value>(?<=")[^"]*"|(?<=\')[^\']*\'|[^\s"\',;\]\)\}>&\[]+)~i';

        $replaced = preg_replace_callback(
            $pattern,
            static fn (array $matches): string => $matches['prefix']
                . ($matches['quote'] !== '' ? $matches['quote'] . self::REDACTED . $matches['quote'] : self::REDACTED),
            $text,
        );

        return $replaced ?? $text;
    }

    /**
     * @param array<mixed> $extraSecrets
     */
    private static function replaceExtraSecrets(string $text, array $extraSecrets): string
    {
        $secrets = [];
        foreach ($extraSecrets as $secret) {
            if (is_string($secret) && mb_strlen($secret, 'UTF-8') >= 8) {
                $secrets[] = $secret;
            }
        }

        if ($secrets === []) {
            return $text;
        }

        usort($secrets, static fn (string $left, string $right): int => strlen($right) <=> strlen($left));

        return str_replace($secrets, self::REDACTED, $text);
    }

    private static function isSensitiveKey(string $key): bool
    {
        $lowerKey = mb_strtolower($key, 'UTF-8');
        foreach (self::SENSITIVE_KEY_PARTS as $part) {
            if (str_contains($lowerKey, $part)) {
                return true;
            }
        }

        return false;
    }

    private static function replace(string $pattern, string $replacement, string $subject): string
    {
        return preg_replace($pattern, $replacement, $subject) ?? $subject;
    }
}
