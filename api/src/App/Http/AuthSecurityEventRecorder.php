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
 * Best-effort security event recording for the auth handlers.
 *
 * Recording never changes the authentication answer: repository
 * failures are swallowed, and event contents are never logged here.
 */
final class AuthSecurityEventRecorder
{
    public function __construct(
        private readonly ?SecurityEventRepositoryInterface $securityEvents,
    ) {
    }

    public function record(
        ?int $accountId,
        ?string $canonicalUsername,
        SecurityEventType $type,
        ?string $authMethod,
        ?string $ipAddress,
        ?string $userAgent,
    ): void {
        if ($this->securityEvents === null) {
            return;
        }

        try {
            $this->securityEvents->record(
                $accountId,
                $canonicalUsername,
                $type,
                $authMethod,
                $ipAddress,
                $userAgent,
            );
        } catch (Throwable) {
            // Best-effort: event storage must never change the
            // answer, and event contents are never logged here.
        }
    }
}
