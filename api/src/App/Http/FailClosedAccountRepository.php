<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Auth\AccountRepositoryInterface;
use App\Auth\GameAccountRecord;

/**
 * Fail-closed account repository for zero-argument wiring.
 *
 * Every lookup finds no account and nothing is stored, so login
 * reads find no account and registration saves nothing. Real
 * PDO-backed services replace this once the wiring lands.
 */
final class FailClosedAccountRepository implements AccountRepositoryInterface
{
    public function findByUsername(string $canonicalUsername): ?GameAccountRecord
    {
        return null;
    }

    public function findById(int $accountId): ?GameAccountRecord
    {
        return null;
    }

    public function createAccount(string $username, string $salt, string $verifier): int
    {
        return 0;
    }

    public function saveVerifierIfUnchanged(
        int $accountId,
        string $expectedSalt,
        string $expectedVerifier,
        string $salt,
        string $verifier,
    ): bool {
        return false;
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
