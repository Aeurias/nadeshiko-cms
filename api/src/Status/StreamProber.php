<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Status;

use InvalidArgumentException;
use Throwable;

/**
 * Production TCP prober over PHP streams.
 *
 * Opens a plain TCP connection with stream_socket_client(), then
 * closes the handle immediately without sending any data. A
 * completed connection means something is listening on the port;
 * the realm services speak their own protocols after that point,
 * so no handshake is attempted here.
 *
 * This prober never throws: an empty host, an out-of-range port, a
 * refused or timed-out connection, and any stream warning are all
 * reported as false. A non-positive or non-finite per-call timeout
 * falls back to the configured default timeout so a misconfigured
 * caller cannot silently remove the timeout.
 */
final class StreamProber implements ProberInterface
{
    public const float DEFAULT_TIMEOUT_SECONDS = 1.5;

    public function __construct(
        private readonly float $defaultTimeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
    ) {
        if (!is_finite($this->defaultTimeoutSeconds) || $this->defaultTimeoutSeconds <= 0.0) {
            throw new InvalidArgumentException('Default probe timeout must be a positive finite number of seconds.');
        }
    }

    public function isReachable(string $host, int $port, float $timeoutSeconds): bool
    {
        if ($host === '' || $port < 1 || $port > 65535) {
            return false;
        }

        $timeout = is_finite($timeoutSeconds) && $timeoutSeconds > 0.0
            ? $timeoutSeconds
            : $this->defaultTimeoutSeconds;

        try {
            $socket = @stream_socket_client(
                'tcp://' . $host . ':' . $port,
                $errno,
                $errstr,
                $timeout,
            );
        } catch (Throwable) {
            return false;
        }

        if (!is_resource($socket)) {
            return false;
        }

        fclose($socket);

        return true;
    }
}
