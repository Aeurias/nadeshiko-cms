<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth\OAuth;

/**
 * Normalisation shared by provider profile extractors.
 *
 * Each provider chooses which raw field to pass, so the fallback
 * rules stay visible in its definition while the conversions that
 * must match OAuthUserProfile's expectations live here.
 */
final class OAuthProfileFields
{
    public static function identifier(mixed $rawId): string
    {
        return is_string($rawId) ? $rawId : (is_int($rawId) ? (string) $rawId : '');
    }

    public static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    public static function preferred(mixed $preferred, mixed $fallback): ?string
    {
        if (is_string($preferred) && trim($preferred) !== '') {
            return $preferred;
        }

        return self::stringOrNull($fallback);
    }
}
