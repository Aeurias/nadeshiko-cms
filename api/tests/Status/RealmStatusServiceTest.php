<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Status;

use App\Status\RealmStatusService;
use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RealmStatusServiceTest extends TestCase
{
    private const string HOST = 'realm-internal.example';

    public function testBothUpReturnsExactPayloadShape(): void
    {
        $prober = new FakeProber([3724 => true, 8085 => true]);
        $reader = new FakeOnlineCountReader(7);

        $status = $this->service($prober, $reader)->getStatus();

        self::assertSame(
            [
                'auth_up' => true,
                'world_up' => true,
                'online_count' => 7,
                'checked_at' => '2026-12-15T12:00:00Z',
            ],
            $status,
        );
        self::assertSame(['host' => self::HOST, 'port' => 3724, 'timeout' => 1.5], $prober->calls[0]);
        self::assertSame(['host' => self::HOST, 'port' => 8085, 'timeout' => 1.5], $prober->calls[1]);
        self::assertSame(1, $reader->calls);
    }

    public function testAuthDownWorldUpReturnsCount(): void
    {
        $status = $this->service(
            new FakeProber([3724 => false, 8085 => true]),
            new FakeOnlineCountReader(3),
        )->getStatus();

        self::assertSame(
            [
                'auth_up' => false,
                'world_up' => true,
                'online_count' => 3,
                'checked_at' => '2026-12-15T12:00:00Z',
            ],
            $status,
        );
    }

    public function testWorldDownStillReturnsReadableCount(): void
    {
        $reader = new FakeOnlineCountReader(5);

        $status = $this->service(
            new FakeProber([3724 => true, 8085 => false]),
            $reader,
        )->getStatus();

        // Documented v1 decision: the count is returned whenever the
        // database read succeeds, even when the world probe fails.
        self::assertFalse($status['world_up']);
        self::assertSame(5, $status['online_count']);
        self::assertSame(1, $reader->calls);
    }

    public function testBothDownReturnsZeroCountWhenReaderSucceeds(): void
    {
        $status = $this->service(
            new FakeProber([3724 => false, 8085 => false]),
            new FakeOnlineCountReader(0),
        )->getStatus();

        self::assertSame(
            [
                'auth_up' => false,
                'world_up' => false,
                'online_count' => 0,
                'checked_at' => '2026-12-15T12:00:00Z',
            ],
            $status,
        );
    }

    public function testReaderFailureReturnsNullCountAndStillReturnsProbes(): void
    {
        $reader = new FakeOnlineCountReader(failure: new RuntimeException('database secret detail'));

        $status = $this->service(
            new FakeProber([3724 => true, 8085 => false]),
            $reader,
        )->getStatus();

        // Documented v1 decision: any reader failure becomes a null
        // count; the probe booleans and timestamp still return.
        self::assertSame(
            [
                'auth_up' => true,
                'world_up' => false,
                'online_count' => null,
                'checked_at' => '2026-12-15T12:00:00Z',
            ],
            $status,
        );
        self::assertStringNotContainsString('database secret detail', (string) json_encode($status));
    }

    public function testProberFailureIsReportedAsDownForThatPortOnly(): void
    {
        $status = $this->service(
            new FakeProber([8085 => true], [3724]),
            new FakeOnlineCountReader(2),
        )->getStatus();

        self::assertFalse($status['auth_up']);
        self::assertTrue($status['world_up']);
        self::assertSame(2, $status['online_count']);
    }

    public function testPayloadNeverLeaksHostPortsOrFailureDetail(): void
    {
        $status = $this->service(
            new FakeProber([3724 => true, 8085 => true]),
            new FakeOnlineCountReader(failure: new RuntimeException('connection to realm-internal.example failed')),
        )->getStatus();

        self::assertSame(['auth_up', 'world_up', 'online_count', 'checked_at'], array_keys($status));

        $encoded = (string) json_encode($status);
        self::assertStringNotContainsString(self::HOST, $encoded);
        self::assertStringNotContainsString('3724', $encoded);
        self::assertStringNotContainsString('8085', $encoded);
        self::assertStringNotContainsString('connection to', $encoded);
    }

    public function testCustomPortsAndTimeoutArePassedToProber(): void
    {
        $prober = new FakeProber([1234 => true, 5678 => false]);
        $service = new RealmStatusService(
            host: self::HOST,
            prober: $prober,
            onlineCountReader: new FakeOnlineCountReader(1),
            clock: self::fixedClock(),
            authPort: 1234,
            worldPort: 5678,
            probeTimeoutSeconds: 0.25,
        );

        $status = $service->getStatus();

        self::assertTrue($status['auth_up']);
        self::assertFalse($status['world_up']);
        self::assertSame(['host' => self::HOST, 'port' => 1234, 'timeout' => 0.25], $prober->calls[0]);
        self::assertSame(['host' => self::HOST, 'port' => 5678, 'timeout' => 0.25], $prober->calls[1]);
    }

    public function testCheckedAtIsConvertedToUtcZuluString(): void
    {
        $service = new RealmStatusService(
            host: self::HOST,
            prober: new FakeProber([3724 => true, 8085 => true]),
            onlineCountReader: new FakeOnlineCountReader(0),
            clock: static fn (): DateTimeImmutable => new DateTimeImmutable('2026-12-15T14:30:00+02:00'),
        );

        self::assertSame('2026-12-15T12:30:00Z', $service->getStatus()['checked_at']);
    }

    public function testDefaultClockProducesCurrentUtcTimestamp(): void
    {
        $service = new RealmStatusService(
            host: self::HOST,
            prober: new FakeProber([3724 => true, 8085 => true]),
            onlineCountReader: new FakeOnlineCountReader(0),
        );

        $checkedAt = $service->getStatus()['checked_at'];

        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $checkedAt);
        self::assertEqualsWithDelta(time(), (new DateTimeImmutable($checkedAt))->getTimestamp(), 2);
    }

    public function testDefaultPortsAreAuth3724AndWorld8085(): void
    {
        $service = new RealmStatusService(
            host: self::HOST,
            prober: new FakeProber([3724 => true, 8085 => true]),
            onlineCountReader: new FakeOnlineCountReader(0),
        );

        $status = $service->getStatus();

        self::assertTrue($status['auth_up']);
        self::assertTrue($status['world_up']);
        self::assertEqualsWithDelta(1.5, RealmStatusService::DEFAULT_PROBE_TIMEOUT_SECONDS, 0.001);
    }

    public function testEmptyHostIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->service(new FakeProber(), new FakeOnlineCountReader(), host: '  ');
    }

    public function testOutOfRangePortsAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RealmStatusService(
            host: self::HOST,
            prober: new FakeProber(),
            onlineCountReader: new FakeOnlineCountReader(),
            clock: self::fixedClock(),
            authPort: 0,
        );
    }

    public function testOutOfRangeWorldPortIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RealmStatusService(
            host: self::HOST,
            prober: new FakeProber(),
            onlineCountReader: new FakeOnlineCountReader(),
            clock: self::fixedClock(),
            worldPort: 65536,
        );
    }

    public function testNonPositiveProbeTimeoutIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RealmStatusService(
            host: self::HOST,
            prober: new FakeProber(),
            onlineCountReader: new FakeOnlineCountReader(),
            clock: self::fixedClock(),
            probeTimeoutSeconds: 0.0,
        );
    }

    private function service(
        FakeProber $prober,
        FakeOnlineCountReader $reader,
        string $host = self::HOST,
    ): RealmStatusService {
        return new RealmStatusService(
            host: $host,
            prober: $prober,
            onlineCountReader: $reader,
            clock: self::fixedClock(),
        );
    }

    /**
     * @return Closure(): DateTimeImmutable
     */
    private static function fixedClock(): Closure
    {
        return static fn (): DateTimeImmutable => new DateTimeImmutable('2026-12-15T12:00:00+00:00');
    }
}
