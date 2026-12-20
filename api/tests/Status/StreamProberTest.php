<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Status;

use App\Status\StreamProber;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class StreamProberTest extends TestCase
{
    public function testClosedPortReturnsFalseQuickly(): void
    {
        $prober = new StreamProber();

        $startedAt = microtime(true);
        $reachable = $prober->isReachable('127.0.0.1', 1, 0.2);
        $elapsedSeconds = microtime(true) - $startedAt;

        self::assertFalse($reachable);
        self::assertLessThan(1.0, $elapsedSeconds, 'A refused local connection must fail fast, not at the timeout.');
    }

    public function testListeningPortReturnsTrue(): void
    {
        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if (!is_resource($server)) {
            self::fail('Could not open a test listening socket: ' . $errstr);
        }

        try {
            $name = stream_socket_get_name($server, false);
            self::assertIsString($name);
            $separatorPosition = strrpos($name, ':');
            self::assertNotFalse($separatorPosition);
            $port = (int) substr($name, $separatorPosition + 1);
            self::assertGreaterThan(0, $port);

            self::assertTrue((new StreamProber())->isReachable('127.0.0.1', $port, 0.5));
        } finally {
            fclose($server);
        }
    }

    public function testInvalidHostOrPortReturnsFalseWithoutThrowing(): void
    {
        $prober = new StreamProber();

        self::assertFalse($prober->isReachable('', 8085, 0.2));
        self::assertFalse($prober->isReachable('127.0.0.1', 0, 0.2));
        self::assertFalse($prober->isReachable('127.0.0.1', 65536, 0.2));
        self::assertFalse($prober->isReachable('127.0.0.1', -1, 0.2));
    }

    public function testNonPositivePerCallTimeoutFallsBackToConfiguredDefault(): void
    {
        $prober = new StreamProber(0.2);

        $startedAt = microtime(true);
        self::assertFalse($prober->isReachable('127.0.0.1', 1, 0.0));
        self::assertFalse($prober->isReachable('127.0.0.1', 1, NAN));
        self::assertLessThan(1.0, microtime(true) - $startedAt);
    }

    public function testDefaultTimeoutIsOneAndHalfSeconds(): void
    {
        self::assertEqualsWithDelta(1.5, StreamProber::DEFAULT_TIMEOUT_SECONDS, 0.001);
    }

    public function testInvalidDefaultTimeoutIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new StreamProber(0.0);
    }
}
