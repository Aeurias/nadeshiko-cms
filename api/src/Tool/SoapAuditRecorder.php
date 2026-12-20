<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tool;

use Closure;
use DateTimeImmutable;
use Throwable;

/**
 * Best-effort audit writes for SOAP tool runs.
 *
 * An audit failure never masks the command result or the command
 * exception. A failed command records the exception class only,
 * never its text.
 */
final class SoapAuditRecorder
{
    /**
     * @param Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private readonly ToolAuditRepositoryInterface $audit,
        private readonly Closure $clock,
    ) {
    }

    public function record(
        int $actorAccountId,
        string $tool,
        string $characterName,
        ?int $referenceId,
        bool $success,
        ?string $errorClass,
    ): void {
        try {
            $now = ($this->clock)();

            $this->audit->record(
                $actorAccountId,
                $tool,
                $characterName,
                $referenceId,
                $success,
                $errorClass,
                $now,
            );
        } catch (Throwable) {
        }
    }
}
