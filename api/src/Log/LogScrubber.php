<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Log;

/**
 * Last defence before a secret hits a log. Not a licence to log
 * secrets: never write them there in the first place.
 * Scrubs caller secrets, auth headers, values of keys like
 * password/token/secret/salt, and long hex after such keys.
 * Holes are expected: plain prose secrets sail through. Pass
 * known secrets via $extraSecrets. LogMailer is not scrubbed:
 * dev only, and its log holds live tokens. Treat it as secret.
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
