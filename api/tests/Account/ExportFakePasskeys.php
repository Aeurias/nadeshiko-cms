<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Account;

use App\Auth\Passkey\PasskeyCredentialRecord;
use App\Auth\Passkey\PasskeyCredentialRepositoryInterface;
use DateTimeImmutable;

final class ExportFakePasskeys implements PasskeyCredentialRepositoryInterface
{
    /**
     * @var list<PasskeyCredentialRecord>
     */
    public array $records = [];

    public string $lastCoseKey = 'SECRET-COSE-KEY';

    public function create(
        int $accountId,
        string $credentialId,
        string $publicKeyCose,
        int $signCount,
        array $transports,
        ?string $name,
        DateTimeImmutable $now,
    ): int {
        return 1;
    }

    public function findByCredentialId(string $credentialId): ?PasskeyCredentialRecord
    {
        return null;
    }

    public function listForAccount(int $accountId): array
    {
        return array_values(array_filter(
            $this->records,
            static fn (PasskeyCredentialRecord $record): bool => $record->accountId === $accountId,
        ));
    }

    public function rename(int $id, int $accountId, string $name): bool
    {
        return false;
    }

    public function delete(int $id, int $accountId): bool
    {
        return false;
    }

    public function touchSignCount(string $credentialId, int $signCount, DateTimeImmutable $now): void
    {
    }
}
