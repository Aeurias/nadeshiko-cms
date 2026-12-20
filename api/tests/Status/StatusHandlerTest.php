<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Status;

use App\App\Http\StatusHandler;
use App\App\Routes;
use App\App\Wiring\RouteHandlers;
use App\Status\RealmStatusService;
use App\Status\StatusCache;
use Closure;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

final class StatusHandlerTest extends TestCase
{
    private const string HOST = 'realm-internal.example';

    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'nadeshiko-status-handler-tests-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->tempDir, 0777, true));
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
        parent::tearDown();
    }

    public function testNullServiceReturnsDegradedPayload(): void
    {
        $handler = new StatusHandler(null, null, self::fixedClock());

        $response = $handler->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/status'),
            (new ResponseFactory())->createResponse(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('public, max-age=60', $response->getHeaderLine('Cache-Control'));
        self::assertSame(
            [
                'auth_up' => false,
                'world_up' => false,
                'online_count' => null,
                'checked_at' => '2026-12-15T12:00:00Z',
            ],
            $this->decodeBody((string) $response->getBody()),
        );
    }

    public function testServicePayloadIsReturnedWithoutCache(): void
    {
        $handler = new StatusHandler($this->service(), null, self::fixedClock());

        $response = $handler->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/status'),
            (new ResponseFactory())->createResponse(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(
            [
                'auth_up' => true,
                'world_up' => true,
                'online_count' => 7,
                'checked_at' => '2026-12-15T12:00:00Z',
            ],
            $this->decodeBody((string) $response->getBody()),
        );
    }

    public function testCachedHitCallsServiceOnceAcrossTwoCalls(): void
    {
        $prober = new FakeProber([3724 => true, 8085 => true]);
        $reader = new FakeOnlineCountReader(7);
        $cache = new StatusCache($this->tempDir, 60, self::fixedClock());
        $handler = new StatusHandler($this->service($prober, $reader), $cache, self::fixedClock());

        $first = $handler->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/status'),
            (new ResponseFactory())->createResponse(),
        );
        $second = $handler->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/status'),
            (new ResponseFactory())->createResponse(),
        );

        self::assertSame((string) $first->getBody(), (string) $second->getBody());
        self::assertSame(1, $reader->calls);
        self::assertCount(2, $prober->calls);
    }

    public function testThrowingProducerReturnsDegradedPayloadWithoutFailureDetail(): void
    {
        $service = new RealmStatusService(
            host: self::HOST,
            prober: new FakeProber([3724 => true, 8085 => true]),
            onlineCountReader: new FakeOnlineCountReader(7),
            clock: static function (): DateTimeImmutable {
                throw new RuntimeException('probe failed for ' . self::HOST . ':3724');
            },
        );
        $handler = new StatusHandler($service, null, self::fixedClock());

        $response = $handler->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/status'),
            (new ResponseFactory())->createResponse(),
        );

        $body = (string) $response->getBody();
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            [
                'auth_up' => false,
                'world_up' => false,
                'online_count' => null,
                'checked_at' => '2026-12-15T12:00:00Z',
            ],
            $this->decodeBody($body),
        );
        self::assertStringNotContainsString(self::HOST, $body);
        self::assertStringNotContainsString('3724', $body);
        self::assertStringNotContainsString('8085', $body);
    }

    public function testStatusRouteReturnsServicePayloadWithoutHostOrPorts(): void
    {
        $app = AppFactory::create(new ResponseFactory());
        $handler = new StatusHandler($this->service(), null, self::fixedClock());
        Routes::register($app, null, new RouteHandlers(status: $handler));

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/status.json');
        $response = $app->handle($request);
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(
            [
                'auth_up' => true,
                'world_up' => true,
                'online_count' => 7,
                'checked_at' => '2026-12-15T12:00:00Z',
            ],
            $this->decodeBody($body),
        );
        self::assertStringNotContainsString(self::HOST, $body);
        self::assertStringNotContainsString('3724', $body);
        self::assertStringNotContainsString('8085', $body);
    }

    public function testStatusRouteWithoutInjectedHandlerReturnsDegradedPayload(): void
    {
        $app = AppFactory::create(new ResponseFactory());
        Routes::register($app);

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/status.json');
        $response = $app->handle($request);
        $body = (string) $response->getBody();
        $payload = $this->decodeBody($body);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(['auth_up', 'world_up', 'online_count', 'checked_at'], array_keys($payload));
        self::assertFalse($payload['auth_up']);
        self::assertFalse($payload['world_up']);
        self::assertNull($payload['online_count']);
        self::assertIsString($payload['checked_at']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $payload['checked_at']);
    }

    private function service(?FakeProber $prober = null, ?FakeOnlineCountReader $reader = null): RealmStatusService
    {
        return new RealmStatusService(
            host: self::HOST,
            prober: $prober ?? new FakeProber([3724 => true, 8085 => true]),
            onlineCountReader: $reader ?? new FakeOnlineCountReader(7),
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

    /**
     * @return array<string, mixed>
     */
    private function decodeBody(string $body): array
    {
        $decoded = json_decode($body, true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $entries = scandir($path);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $child = $path . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($child)) {
                $this->removeDirectory($child);
            } else {
                unlink($child);
            }
        }

        rmdir($path);
    }
}
