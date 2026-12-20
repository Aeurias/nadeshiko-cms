<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Auth\AccountRepositoryInterface;
use App\Auth\SecurityEventRepositoryInterface;
use App\Auth\SecurityEventType;
use App\Auth\Srp6Verifier;
use Throwable;

/**
 * Best-effort passkey security events.
 *
 * Event storage must never change the authentication answer, and
 * event contents are never logged here. The canonical username is
 * resolved defensively: a lookup failure records the event without
 * a username instead of failing the sign-in.
 */
final class PasskeySecurityEvents
{
    public function __construct(
        private readonly ?SecurityEventRepositoryInterface $events,
        private readonly AccountRepositoryInterface $accounts,
    ) {
    }

    public function recordRegistration(
        int $accountId,
        string $canonicalUsername,
        string $ipAddress,
        string $userAgent,
    ): void {
        $this->record(
            $accountId,
            $canonicalUsername,
            SecurityEventType::PasskeyRegistered,
            'passkey',
            $ipAddress,
            $userAgent,
        );
    }

    public function recordLoginFailure(string $ipAddress, string $userAgent): void
    {
        $this->record(null, null, SecurityEventType::LoginFailure, 'passkey', $ipAddress, $userAgent);
    }

    public function recordLoginSuccess(int $accountId, string $ipAddress, string $userAgent): void
    {
        $this->record(
            $accountId,
            $this->canonicalUsernameFor($accountId),
            SecurityEventType::LoginSuccess,
            'passkey',
            $ipAddress,
            $userAgent,
        );
    }

    private function record(
        ?int $accountId,
        ?string $canonicalUsername,
        SecurityEventType $type,
        ?string $authMethod,
        ?string $ipAddress,
        ?string $userAgent,
    ): void {
        if ($this->events === null) {
            return;
        }

        try {
            $this->events->record(
                $accountId,
                $canonicalUsername,
                $type,
                $authMethod,
                $ipAddress,
                $userAgent,
            );
        } catch (Throwable) {
        }
    }

    private function canonicalUsernameFor(int $accountId): ?string
    {
        try {
            $account = $this->accounts->findById($accountId);
        } catch (Throwable) {
            return null;
        }

        return $account === null ? null : Srp6Verifier::asciiUpperOnlyLatin($account->username);
    }
}
