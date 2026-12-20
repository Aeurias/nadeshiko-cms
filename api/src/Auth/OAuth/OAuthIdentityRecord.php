<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth\OAuth;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * One stored oauth_identities row, as the repository keeps it.
 *
 * accountId is a plain copy of acore_auth.account.id learned
 * at link time while the account owner was signed in; there
 * is no foreign key because that table lives in another
 * database. email is the provider-reported address captured
 * at link time and is never used to match an account.
 *
 * Strings are trimmed and capped at their column lengths in
 * code points. The email follows OAuthUserProfile: validated
 * and lowercased, with an address that does not validate
 * stored as null.
 */
final readonly class OAuthIdentityRecord
{
    private const PROVIDER_MAX_CODE_POINTS = 32;
    private const PROVIDER_USER_ID_MAX_CODE_POINTS = 255;
    private const EMAIL_MAX_CODE_POINTS = 254;

    public string $provider;
    public string $providerUserId;
    public ?string $email;

    public function __construct(
        public int $id,
        string $provider,
        string $providerUserId,
        public int $accountId,
        ?string $email,
        public DateTimeImmutable $createdAt,
        public ?DateTimeImmutable $lastLoginAt,
    ) {
        if ($this->id < 1) {
            throw new InvalidArgumentException('OAuth identity id must be positive.');
        }

        if ($this->accountId < 1) {
            throw new InvalidArgumentException('OAuth identity account id must be positive.');
        }

        $provider = trim($provider);
        if ($provider === '' || !mb_check_encoding($provider, 'UTF-8')
            || mb_strlen($provider, 'UTF-8') > self::PROVIDER_MAX_CODE_POINTS) {
            throw new InvalidArgumentException('OAuth identity provider is invalid.');
        }

        $providerUserId = trim($providerUserId);
        if ($providerUserId === '' || !mb_check_encoding($providerUserId, 'UTF-8')
            || mb_strlen($providerUserId, 'UTF-8') > self::PROVIDER_USER_ID_MAX_CODE_POINTS) {
            throw new InvalidArgumentException('OAuth identity provider user id is invalid.');
        }

        $this->provider = $provider;
        $this->providerUserId = $providerUserId;
        $this->email = self::normaliseEmail($email);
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

        $normalised = mb_substr(mb_strtolower($trimmed, 'UTF-8'), 0, self::EMAIL_MAX_CODE_POINTS, 'UTF-8');
        if (filter_var($normalised, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        return $normalised;
    }
}
