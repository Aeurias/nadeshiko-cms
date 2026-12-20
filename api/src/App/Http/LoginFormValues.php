<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

/**
 * Parsed login form fields.
 *
 * remember_me accepts the checkbox's boolean true or the usual
 * truthy strings, case-insensitively.
 */
final readonly class LoginFormValues
{
    public function __construct(
        public string $username,
        public string $password,
        public bool $rememberMe,
    ) {
    }

    /**
     * @param array<string, mixed> $values
     */
    public static function from(array $values): self
    {
        return new self(
            HttpSupport::stringValue($values, 'username'),
            HttpSupport::stringValue($values, 'password'),
            self::rememberMe($values),
        );
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function rememberMe(array $values): bool
    {
        $value = $values['remember_me'] ?? null;
        if ($value === true) {
            return true;
        }

        return is_string($value) && in_array(strtolower($value), ['1', 'true', 'on', 'yes'], true);
    }
}
