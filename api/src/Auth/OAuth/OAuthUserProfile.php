<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth\OAuth;

use InvalidArgumentException;

/**
 * The provider user behind one exchanged authorization code.
 *
 * providerUserId is the provider's stable subject id and must
 * be non-empty once trimmed. Nullable strings follow the
 * SecurityEventRecord rule: trimmed, empty becomes null, and
 * values are capped at their column or display length in code
 * points by mb_substr. The email address is lowercased and
 * validated instead; an address that is too long or does not
 * validate becomes null rather than failing the sign-in,
 * because the provider user id alone identifies the linked
 * account.
 */
final readonly class OAuthUserProfile
{
    private const PROVIDER_USER_ID_MAX_CODE_POINTS = 255;
    private const EMAIL_MAX_CODE_POINTS = 254;
    private const DISPLAY_NAME_MAX_CODE_POINTS = 255;

    public string $providerUserId;
    public ?string $email;
    public ?string $displayName;

    public function __construct(string $providerUserId, ?string $email, ?string $displayName)
    {
        $providerUserId = trim($providerUserId);
        if ($providerUserId === '') {
            throw new InvalidArgumentException('OAuth provider user id must not be empty.');
        }

        if (!mb_check_encoding($providerUserId, 'UTF-8')
            || mb_strlen($providerUserId, 'UTF-8') > self::PROVIDER_USER_ID_MAX_CODE_POINTS) {
            throw new InvalidArgumentException('OAuth provider user id is invalid.');
        }

        $this->providerUserId = $providerUserId;
        $this->email = self::normaliseEmail($email);
        $this->displayName = self::normaliseNullable($displayName, self::DISPLAY_NAME_MAX_CODE_POINTS);
    }

    private static function normaliseEmail(?string $email): ?string
    {
        if ($email === null) {
            return null;
        }

        $trimmed = trim($email);
        if ($trimmed === '' || !mb_check_encoding($trimmed, 'UTF-8')) {
            return null;
        }

        $normalised = mb_strtolower($trimmed, 'UTF-8');
        if (mb_strlen($normalised, 'UTF-8') > self::EMAIL_MAX_CODE_POINTS) {
            return null;
        }

        if (filter_var($normalised, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        return $normalised;
    }

    private static function normaliseNullable(?string $value, int $maxCodePoints): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);
        if (!mb_check_encoding($trimmed, 'UTF-8')) {
            return null;
        }

        $normalised = mb_substr($trimmed, 0, $maxCodePoints, 'UTF-8');

        return $normalised === '' ? null : $normalised;
    }
}
