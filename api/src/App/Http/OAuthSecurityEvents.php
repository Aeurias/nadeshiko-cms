<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Auth\SecurityEventRepositoryInterface;
use App\Auth\SecurityEventType;
use Throwable;

/**
 * Best-effort OAuth security events.
 *
 * Event storage must never change the authentication answer,
 * matching LoginHandler, so every write swallows its failure.
 */
final class OAuthSecurityEvents
{
    public function __construct(
        private readonly ?SecurityEventRepositoryInterface $events,
    ) {
    }

    public function recordLoginFailure(
        ?int $accountId,
        string $provider,
        string $ipAddress,
        string $userAgent,
    ): void {
        $this->record($accountId, SecurityEventType::LoginFailure, $provider, $ipAddress, $userAgent);
    }

    public function recordLoginSuccess(
        int $accountId,
        string $provider,
        string $ipAddress,
        string $userAgent,
    ): void {
        $this->record($accountId, SecurityEventType::LoginSuccess, $provider, $ipAddress, $userAgent);
    }

    public function recordLinked(
        int $accountId,
        string $provider,
        string $ipAddress,
        string $userAgent,
    ): void {
        $this->record($accountId, SecurityEventType::OauthLinked, $provider, $ipAddress, $userAgent);
    }

    public function recordUnlinked(
        int $accountId,
        string $provider,
        string $ipAddress,
        string $userAgent,
    ): void {
        $this->record($accountId, SecurityEventType::OauthUnlinked, $provider, $ipAddress, $userAgent);
    }

    private function record(
        ?int $accountId,
        SecurityEventType $type,
        string $provider,
        string $ipAddress,
        string $userAgent,
    ): void {
        if ($this->events === null) {
            return;
        }

        try {
            $this->events->record(
                $accountId,
                null,
                $type,
                'oauth:' . $provider,
                $ipAddress,
                $userAgent,
            );
        } catch (Throwable) {
        }
    }
}
