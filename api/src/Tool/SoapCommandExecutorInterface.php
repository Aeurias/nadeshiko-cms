<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tool;

/**
 * Runs one already-built SOAP command string.
 *
 * Callers build the string only from the fixed templates in
 * SoapGateway. There is deliberately no free-text command
 * surface here: the executor runs on a gmlevel credential, so
 * arbitrary input must never become a command.
 *
 * Implementations return the raw reply text on success and
 * throw ToolCommandException with the fixed scrubbed message
 * on any failure.
 */
interface SoapCommandExecutorInterface
{
    public function execute(string $command): string;
}
