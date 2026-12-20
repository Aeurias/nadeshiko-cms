<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tool;

/**
 * Executes one SOAP command and records its outcome.
 *
 * The executor runs on a gmlevel credential, so callers build the
 * command from fixed templates and validated slots only.
 */
final class SoapToolRunner
{
    public function __construct(
        private readonly SoapCommandExecutorInterface $executor,
        private readonly SoapAuditRecorder $audit,
    ) {
    }

    public function execute(string $command): string
    {
        return $this->executor->execute($command);
    }

    public function run(
        int $actorAccountId,
        string $tool,
        string $characterName,
        ?int $referenceId,
        string $command,
    ): string {
        try {
            $reply = $this->executor->execute($command);
        } catch (ToolCommandException $exception) {
            $this->audit->record($actorAccountId, $tool, $characterName, $referenceId, false, $exception::class);
            throw $exception;
        }

        $this->audit->record($actorAccountId, $tool, $characterName, $referenceId, true, null);

        return $reply;
    }
}
