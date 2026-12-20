<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth;

use App\Auth\AccountRepositoryInterface;
use App\Auth\GameAccountRecord;

/**
 * In-memory game accounts for the admin bootstrap tests.
 */
final class AdminBootstrapFakeAccountRepository implements AccountRepositoryInterface
{
    /** @var array<string, GameAccountRecord> */
    public array $byUsername = [];

    /** @var array<int, string> */
    public array $emailsById = [];

    public function findByUsername(string $canonicalUsername): ?GameAccountRecord
    {
        return $this->byUsername[$canonicalUsername] ?? null;
    }

    public function findById(int $accountId): ?GameAccountRecord
    {
        foreach ($this->byUsername as $record) {
            if ($record->id === $accountId) {
                return $record;
            }
        }

        return null;
    }

    public function createAccount(string $username, string $salt, string $verifier): int
    {
        $accountId = 1000 + count($this->byUsername) + 1;
        $this->byUsername[$username] = new GameAccountRecord($accountId, $username, $salt, $verifier);

        return $accountId;
    }

    public function saveVerifierIfUnchanged(
        int $accountId,
        string $expectedSalt,
        string $expectedVerifier,
        string $salt,
        string $verifier,
    ): bool {
        $record = $this->findById($accountId);
        if ($record === null || $record->salt !== $expectedSalt || $record->verifier !== $expectedVerifier) {
            return false;
        }

        $this->saveVerifier($accountId, $salt, $verifier);

        return true;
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
        foreach ($this->byUsername as $canonicalUsername => $record) {
            if ($record->id === $accountId) {
                $this->byUsername[$canonicalUsername] = new GameAccountRecord(
                    $record->id,
                    $record->username,
                    $salt,
                    $verifier,
                );
            }
        }
    }

    public function saveEmail(int $accountId, string $email): void
    {
        $this->emailsById[$accountId] = $email;
    }

    public function addAccount(int $id, string $username): GameAccountRecord
    {
        $record = new GameAccountRecord(
            $id,
            $username,
            str_repeat("\x01", 32),
            str_repeat("\x02", 32),
        );
        $this->byUsername[$username] = $record;

        return $record;
    }
}
