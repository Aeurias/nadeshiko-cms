<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Account;

use App\Auth\OAuth\OAuthIdentityRecord;
use App\Auth\OAuth\OAuthIdentityRepositoryInterface;
use DateTimeImmutable;

final class ExportFakeIdentities implements OAuthIdentityRepositoryInterface
{
    /**
     * @var list<OAuthIdentityRecord>
     */
    public array $records = [];

    public function findByProvider(string $provider, string $providerUserId): ?OAuthIdentityRecord
    {
        return null;
    }

    public function findForAccount(string $provider, int $accountId): ?OAuthIdentityRecord
    {
        return null;
    }

    public function listForAccount(int $accountId): array
    {
        return array_values(array_filter(
            $this->records,
            static fn (OAuthIdentityRecord $record): bool => $record->accountId === $accountId,
        ));
    }

    public function linkAccount(string $provider, string $providerUserId, int $accountId, ?string $email): OAuthIdentityRecord
    {
        throw new \LogicException('Not used by export tests.');
    }

    public function touchLogin(string $provider, string $providerUserId, DateTimeImmutable $at): void
    {
    }

    public function deleteForAccount(string $provider, int $accountId): void
    {
    }
}
