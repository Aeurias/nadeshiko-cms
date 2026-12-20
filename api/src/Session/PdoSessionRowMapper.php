<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Session;

use App\Database\PdoValueMapping;

/**
 * Maps a sessions table row to a SessionRecord.
 *
 * Column mapping matches PdoSessionRepository: token_hash to
 * $tokenHash, csrf_hash to $csrfTokenHash and last_seen_at to
 * $lastActivityAt. Datetimes come back from the database as UTC
 * 'Y-m-d H:i:s' strings.
 */
final class PdoSessionRowMapper
{
    use PdoValueMapping;

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): SessionRecord
    {
        $stepUpAt = self::rowNullableString($row, 'step_up_at');

        return new SessionRecord(
            tokenHash: self::rowString($row, 'token_hash'),
            accountId: self::rowInt($row, 'account_id'),
            authMethod: self::rowString($row, 'auth_method'),
            csrfTokenHash: self::rowNullableString($row, 'csrf_hash'),
            createdAt: self::parseUtc(self::rowString($row, 'created_at')),
            lastActivityAt: self::parseUtc(self::rowString($row, 'last_seen_at')),
            idleExpiresAt: self::parseUtc(self::rowString($row, 'idle_expires_at')),
            absoluteExpiresAt: self::parseUtc(self::rowString($row, 'absolute_expires_at')),
            stepUpAt: $stepUpAt === null ? null : self::parseUtc($stepUpAt),
            ipAddress: self::rowNullableString($row, 'ip_address'),
            userAgent: self::rowNullableString($row, 'user_agent'),
            claimRestricted: self::rowBool($row, 'claim_restricted'),
        );
    }

    protected static function rowContext(): string
    {
        return 'session column';
    }
}
