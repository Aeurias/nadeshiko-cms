<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

/**
 * Validated passkey form fields.
 *
 * A credential id that is absent or not a positive decimal answers
 * zero, which no stored credential can match, so a malformed id
 * fails as not found rather than reaching the repository.
 */
final class PasskeyFormInput
{
    private const int MAX_NAME_LENGTH = 64;

    /**
     * @param array<string, mixed> $values
     */
    public static function credentialId(array $values): int
    {
        $raw = trim(HttpSupport::stringValue($values, 'credential_id'));
        if ($raw === '' || !ctype_digit($raw)) {
            return 0;
        }

        return (int) $raw;
    }

    /**
     * @param array<string, mixed> $values
     */
    public static function credentialName(array $values): ?string
    {
        $name = trim(HttpSupport::stringValue($values, 'name'));
        if ($name === '' || mb_strlen($name, 'UTF-8') > self::MAX_NAME_LENGTH) {
            return null;
        }

        return $name;
    }
}
