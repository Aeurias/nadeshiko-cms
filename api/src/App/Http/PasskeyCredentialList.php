<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Auth\Passkey\PasskeyCredentialRepositoryInterface;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Browser-ready summary of one account's stored passkeys.
 *
 * Timestamps are rendered in UTC with an explicit suffix so the
 * management page never shows a server-local time.
 */
final class PasskeyCredentialList
{
    public function __construct(
        private readonly PasskeyCredentialRepositoryInterface $credentials,
    ) {
    }

    /**
     * @return list<array{id: int, name: ?string, created_at: string, last_used_at: ?string, transports: list<string>}>
     */
    public function forAccount(int $accountId): array
    {
        $credentialViews = [];
        foreach ($this->credentials->listForAccount($accountId) as $record) {
            $credentialViews[] = [
                'id' => $record->id,
                'name' => $record->name,
                'created_at' => self::formatUtc($record->createdAt),
                'last_used_at' => $record->lastUsedAt === null ? null : self::formatUtc($record->lastUsedAt),
                'transports' => $record->transports,
            ];
        }

        return $credentialViews;
    }

    private static function formatUtc(DateTimeImmutable $timestamp): string
    {
        return $timestamp->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s') . ' UTC';
    }
}
