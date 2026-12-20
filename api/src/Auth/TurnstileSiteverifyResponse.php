<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth;

/**
 * Turns a raw siteverify HTTP response into a verification result.
 *
 * A non-200 status, malformed JSON, success !== true, a hostname
 * mismatch and an action mismatch all fail verification. The token
 * and secret never appear in the result.
 */
final class TurnstileSiteverifyResponse
{
    /**
     * @param array{status: int, body: string} $response
     * @return array<array-key, mixed>|TurnstileVerificationResult
     */
    public static function decode(array $response): array|TurnstileVerificationResult
    {
        if ($response['status'] !== 200) {
            return TurnstileVerificationResult::failure(['http-error']);
        }

        $decoded = json_decode($response['body'], true);
        if (!is_array($decoded)) {
            return TurnstileVerificationResult::failure(['invalid-json']);
        }

        return $decoded;
    }

    /**
     * @param array<array-key, mixed> $decoded
     */
    public static function evaluate(
        array $decoded,
        string $expectedHostname,
        ?string $expectedAction,
    ): TurnstileVerificationResult {
        $hostname = self::nullableStringField($decoded, 'hostname');
        $action = self::nullableStringField($decoded, 'action');

        if (($decoded['success'] ?? null) !== true) {
            return self::unsuccessfulFailure($decoded, $hostname, $action);
        }

        if ($expectedHostname !== '' && $hostname !== $expectedHostname) {
            return TurnstileVerificationResult::failure(['hostname-mismatch'], $hostname, $action);
        }

        if ($expectedAction !== null && $action !== $expectedAction) {
            return TurnstileVerificationResult::failure(['action-mismatch'], $hostname, $action);
        }

        return TurnstileVerificationResult::succeeded($hostname, $action);
    }

    /**
     * @param array<array-key, mixed> $decoded
     */
    private static function unsuccessfulFailure(
        array $decoded,
        ?string $hostname,
        ?string $action,
    ): TurnstileVerificationResult {
        $errorCodes = self::stringList($decoded['error-codes'] ?? null);

        return TurnstileVerificationResult::failure(
            $errorCodes !== [] ? $errorCodes : ['verification-failed'],
            $hostname,
            $action,
        );
    }

    /**
     * @param array<array-key, mixed> $decoded
     */
    private static function nullableStringField(array $decoded, string $key): ?string
    {
        $value = $decoded[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $strings = [];
        foreach ($value as $item) {
            if (is_string($item)) {
                $strings[] = $item;
            }
        }

        return $strings;
    }
}
