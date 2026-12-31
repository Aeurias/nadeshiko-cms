<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Status;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

/**
 * Public status payload. Booleans only: no hosts, ports or
 * error text leave the server. Count is read even if the world
 * probe fails. Count failure gives null, not a dead payload.
 * Handler caches this for 60 seconds.
 */
final class RealmStatusService
{
    public const int DEFAULT_AUTH_PORT = 3724;

    public const int DEFAULT_WORLD_PORT = 8085;

    public const float DEFAULT_PROBE_TIMEOUT_SECONDS = 1.5;

    /**
     * @var Closure(): DateTimeImmutable
     */
    private readonly Closure $clock;

    /**
     * @param null|Closure(): DateTimeImmutable $clock Clock for checked_at, defaults to the current time
     */
    public function __construct(
        private readonly string $host,
        private readonly ProberInterface $prober,
        private readonly OnlineCountReaderInterface $onlineCountReader,
        ?Closure $clock = null,
        private readonly int $authPort = self::DEFAULT_AUTH_PORT,
        private readonly int $worldPort = self::DEFAULT_WORLD_PORT,
        private readonly float $probeTimeoutSeconds = self::DEFAULT_PROBE_TIMEOUT_SECONDS,
    ) {
        if (trim($this->host) === '') {
            throw new InvalidArgumentException('Realm status host must not be empty.');
        }

        self::requireValidPort($this->authPort, 'Auth');
        self::requireValidPort($this->worldPort, 'World');

        if (!is_finite($this->probeTimeoutSeconds) || $this->probeTimeoutSeconds <= 0.0) {
            throw new InvalidArgumentException('Probe timeout must be a positive finite number of seconds.');
        }

        $this->clock = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /**
     * @return array{auth_up: bool, world_up: bool, online_count: ?int, checked_at: string}
     */
    public function getStatus(): array
    {
        $authUp = $this->probe($this->authPort);
        $worldUp = $this->probe($this->worldPort);

        return [
            'auth_up' => $authUp,
            'world_up' => $worldUp,
            'online_count' => $this->onlineCount(),
            'checked_at' => $this->checkedAt(),
        ];
    }

    private function probe(int $port): bool
    {
        try {
            return $this->prober->isReachable($this->host, $port, $this->probeTimeoutSeconds);
        } catch (Throwable) {
            return false;
        }
    }

    private function onlineCount(): ?int
    {
        try {
            return $this->onlineCountReader->countOnline();
        } catch (Throwable) {
            return null;
        }
    }

    private function checkedAt(): string
    {
        return ($this->clock)()
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d\TH:i:s\Z');
    }

    private static function requireValidPort(int $port, string $label): void
    {
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException($label . ' port must be between 1 and 65535.');
        }
    }
}
