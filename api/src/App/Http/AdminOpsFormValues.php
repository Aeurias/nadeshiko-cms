<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;

/**
 * Parses the shared admin-operation form fields.
 */
final class AdminOpsFormValues
{
    /**
     * @param array<string, mixed> $values
     */
    public static function accountId(array $values): ?int
    {
        $raw = trim(HttpSupport::stringValue($values, 'account_id'));
        if ($raw === '' || !ctype_digit($raw)) {
            return null;
        }

        $accountId = (int) $raw;

        return $accountId > 0 ? $accountId : null;
    }

    /**
     * @param array<string, mixed> $values
     */
    public static function reason(array $values): ?string
    {
        $reason = mb_substr(trim(HttpSupport::stringValue($values, 'reason')), 0, 255, 'UTF-8');

        return $reason === '' ? null : $reason;
    }

    /**
     * @param array<string, mixed> $values
     *
     * @throws InvalidArgumentException When a non-empty expiry does not parse.
     */
    public static function expiry(array $values): ?DateTimeImmutable
    {
        $raw = trim(HttpSupport::stringValue($values, 'expires_at'));
        if ($raw === '') {
            return null;
        }

        try {
            return new DateTimeImmutable($raw);
        } catch (Throwable) {
            throw new InvalidArgumentException('Ban expiry must be a valid datetime.');
        }
    }
}
