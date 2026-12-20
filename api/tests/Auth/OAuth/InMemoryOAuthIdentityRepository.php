<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth\OAuth;

use App\Auth\OAuth\OAuthIdentityRecord;
use App\Auth\OAuth\OAuthIdentityRepositoryInterface;
use DateTimeImmutable;

final class InMemoryOAuthIdentityRepository implements OAuthIdentityRepositoryInterface
{
    /**
     * @var array<string, OAuthIdentityRecord>
     */
    private array $records = [];

    private int $nextId = 1;

    public function findForAccount(string $provider, int $accountId): ?OAuthIdentityRecord
    {
        foreach ($this->records as $record) {
            if ($record->provider === $provider && $record->accountId === $accountId) {
                return $record;
            }
        }

        return null;
    }

    /**
     * @return list<OAuthIdentityRecord>
     */
    public function listForAccount(int $accountId): array
    {
        $results = [];
        foreach ($this->records as $record) {
            if ($record->accountId === $accountId) {
                $results[] = $record;
            }
        }
        usort($results, static fn (OAuthIdentityRecord $a, OAuthIdentityRecord $b): int => $a->provider <=> $b->provider);

        return $results;
    }

    public function findByProvider(string $provider, string $providerUserId): ?OAuthIdentityRecord
    {
        return $this->records[$this->key($provider, $providerUserId)] ?? null;
    }

    public function linkAccount(
        string $provider,
        string $providerUserId,
        int $accountId,
        ?string $email,
    ): OAuthIdentityRecord {
        $existing = $this->findByProvider($provider, $providerUserId);
        if ($existing !== null) {
            $record = new OAuthIdentityRecord(
                $existing->id,
                $provider,
                $providerUserId,
                $accountId,
                $email ?? $existing->email,
                $existing->createdAt,
                $existing->lastLoginAt,
            );
        } else {
            $record = new OAuthIdentityRecord(
                $this->nextId++,
                $provider,
                $providerUserId,
                $accountId,
                $email,
                new DateTimeImmutable('2026-12-16 12:00:00 UTC'),
                null,
            );
        }
        $this->records[$this->key($provider, $providerUserId)] = $record;

        return $record;
    }

    public function touchLogin(string $provider, string $providerUserId, DateTimeImmutable $at): void
    {
        $existing = $this->findByProvider($provider, $providerUserId);
        if ($existing === null) {
            return;
        }

        $this->records[$this->key($provider, $providerUserId)] = new OAuthIdentityRecord(
            $existing->id,
            $existing->provider,
            $existing->providerUserId,
            $existing->accountId,
            $existing->email,
            $existing->createdAt,
            $at,
        );
    }

    public function deleteForAccount(string $provider, int $accountId): void
    {
        foreach ($this->records as $key => $record) {
            if ($record->provider === $provider && $record->accountId === $accountId) {
                unset($this->records[$key]);
            }
        }
    }

    private function key(string $provider, string $providerUserId): string
    {
        return $provider . "\0" . $providerUserId;
    }
}
