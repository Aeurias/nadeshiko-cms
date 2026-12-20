<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Tool;

use App\Tool\SoapCommandExecutorInterface;
use App\Tool\ToolCommandException;

/**
 * Records every command it is asked to run. Set $toThrow to
 * make the next and later calls fail with that exception
 * instance; set $reply for the canned success reply.
 */
final class FakeExecutor implements SoapCommandExecutorInterface
{
    /** @var list<string> */
    public array $commands = [];

    public string $reply = 'stub reply';

    public ?ToolCommandException $toThrow = null;

    public function execute(string $command): string
    {
        $this->commands[] = $command;
        if ($this->toThrow !== null) {
            throw $this->toThrow;
        }

        return $this->reply;
    }
}
