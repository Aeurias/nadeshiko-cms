<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Status;

use App\Status\ProberInterface;
use RuntimeException;

/**
 * Test prober with a fixed up or down answer per port.
 *
 * Ports absent from the map answer false. Ports listed in
 * $throwOnPorts throw instead, to prove callers fail soft.
 */
final class FakeProber implements ProberInterface
{
    /**
     * @var list<array{host: string, port: int, timeout: float}>
     */
    public array $calls = [];

    /**
     * @param array<int, bool> $reachableByPort
     * @param list<int>        $throwOnPorts
     */
    public function __construct(
        private readonly array $reachableByPort = [],
        private readonly array $throwOnPorts = [],
    ) {
    }

    public function isReachable(string $host, int $port, float $timeoutSeconds): bool
    {
        $this->calls[] = [
            'host' => $host,
            'port' => $port,
            'timeout' => $timeoutSeconds,
        ];

        if (in_array($port, $this->throwOnPorts, true)) {
            throw new RuntimeException('Fake probe failure.');
        }

        return $this->reachableByPort[$port] ?? false;
    }
}
