<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\Auth\AccountRepositoryInterface;
use App\Auth\GameAccountRecord;
use App\Auth\Srp6Verifier;

/**
 * In-memory game accounts for the sessions step-up tests.
 */
final class ProfileFakeAccountRepository implements AccountRepositoryInterface
{
    /**
     * @var array<int, GameAccountRecord>
     */
    private array $byId = [];

    public function findByUsername(string $canonicalUsername): ?GameAccountRecord
    {
        foreach ($this->byId as $record) {
            if (Srp6Verifier::asciiUpperOnlyLatin($record->username) === $canonicalUsername) {
                return $record;
            }
        }

        return null;
    }

    public function findById(int $accountId): ?GameAccountRecord
    {
        return $this->byId[$accountId] ?? null;
    }

    public function createAccount(string $username, string $salt, string $verifier): int
    {
        $accountId = $this->byId === [] ? 1 : max(array_keys($this->byId)) + 1;
        $this->byId[$accountId] = new GameAccountRecord($accountId, $username, $salt, $verifier);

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
        $record = $this->byId[$accountId] ?? null;
        if ($record !== null) {
            $this->byId[$accountId] = new GameAccountRecord($record->id, $record->username, $salt, $verifier);
        }
    }

    public function saveEmail(int $accountId, string $email): void
    {
    }

    public function addAccount(int $id, string $displayUsername, string $password): GameAccountRecord
    {
        $canonicalUsername = Srp6Verifier::asciiUpperOnlyLatin($displayUsername);
        $registration = Srp6Verifier::makeRegistrationData($canonicalUsername, $password);
        $record = new GameAccountRecord($id, $displayUsername, $registration->salt, $registration->verifier);
        $this->byId[$id] = $record;

        return $record;
    }
}
