<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth\OAuth;

use App\Auth\AccountRepositoryInterface;
use App\Auth\GameAccountRecord;

final class FakeAccountRepository implements AccountRepositoryInterface
{
    public function findByUsername(string $canonicalUsername): ?GameAccountRecord
    {
        return null;
    }

    public function createAccount(string $username, string $salt, string $verifier): int
    {
        return 4242;
    }

    public function findById(int $accountId): ?GameAccountRecord
    {
        return $accountId === 42
            ? new GameAccountRecord(
                id: 42,
                username: 'TESTUSER',
                salt: str_repeat("\x00", 32),
                verifier: str_repeat("\x00", 32),
            )
            : null;
    }

    public function saveVerifierIfUnchanged(
        int $accountId,
        string $expectedSalt,
        string $expectedVerifier,
        string $salt,
        string $verifier,
    ): bool {
        return $accountId === 42
            && $expectedSalt === str_repeat("\x00", 32)
            && $expectedVerifier === str_repeat("\x00", 32);
    }

    /**
     * @return list<GameAccountRecord>
     */
    public function searchByUsername(string $partial, int $limit = 20): array
    {
        return [];
    }

    public function saveVerifier(int $accountId, string $salt, string $verifier): void
    {
    }

    public function saveEmail(int $accountId, string $email): void
    {
    }
}
