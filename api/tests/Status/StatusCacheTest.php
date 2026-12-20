<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Status;

use App\Status\StatusCache;
use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class StatusCacheTest extends TestCase
{
    private string $tempDir;

    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'nadeshiko-status-cache-tests-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->tempDir, 0777, true));
        $this->now = new DateTimeImmutable('2026-12-15T12:00:00+00:00');
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
        parent::tearDown();
    }

    public function testMissComputesPayloadWritesCacheFileAndReturnsIdenticalPayload(): void
    {
        $calls = 0;
        $payload = $this->samplePayload();

        $result = $this->cache()->get(function () use (&$calls, $payload): array {
            $calls++;

            return $payload;
        });

        self::assertSame($payload, $result);
        self::assertSame(1, $calls);

        $cacheFile = $this->cacheFilePath();
        self::assertFileExists($cacheFile);

        $decoded = $this->decodeCacheFile($cacheFile);
        self::assertSame($this->now->getTimestamp(), $decoded['stored_at']);
        self::assertSame($payload, $decoded['payload']);

        clearstatcache(true, $cacheFile);
        self::assertSame($this->now->getTimestamp(), filemtime($cacheFile));
    }

    public function testHitWithinTtlDoesNotRecompute(): void
    {
        $cache = $this->cache();
        $calls = 0;
        $payload = $this->samplePayload();

        $first = $cache->get(function () use (&$calls, $payload): array {
            $calls++;

            return $payload;
        });
        self::assertSame($payload, $first);
        $readCalls = static function () use (&$calls): int {
            return $calls;
        };
        self::assertSame(1, $readCalls());

        $this->now = $this->now->add(new DateInterval('PT30S'));

        $secondCalls = 0;
        $second = $cache->get(function () use (&$secondCalls): array {
            $secondCalls++;

            return $this->samplePayload(99);
        });

        self::assertSame($payload, $second);
        self::assertSame(0, $secondCalls);
        self::assertSame(1, $readCalls());
    }

    public function testExpiredCacheRecomputesAndRewrites(): void
    {
        $cache = $this->cache();
        $calls = 0;

        $first = $cache->get(function () use (&$calls): array {
            $calls++;

            return $this->samplePayload(7);
        });
        self::assertSame($this->samplePayload(7), $first);
        self::assertSame(1, $calls);

        $this->now = $this->now->add(new DateInterval('PT61S'));

        $second = $cache->get(function () use (&$calls): array {
            $calls++;

            return $this->samplePayload(99);
        });

        self::assertSame($this->samplePayload(99), $second);
        self::assertSame(2, $calls);

        $decoded = $this->decodeCacheFile($this->cacheFilePath());
        self::assertSame($this->now->getTimestamp(), $decoded['stored_at']);
        self::assertSame($this->samplePayload(99), $decoded['payload']);

        $thirdCalls = 0;
        $third = $cache->get(function () use (&$thirdCalls): array {
            $thirdCalls++;

            return $this->samplePayload(1);
        });

        self::assertSame($this->samplePayload(99), $third);
        self::assertSame(0, $thirdCalls);
    }

    public function testCorruptJsonCacheFileRecomputesAndNeverThrows(): void
    {
        self::assertNotFalse(file_put_contents($this->cacheFilePath(), '{broken json'));

        $calls = 0;
        $payload = $this->samplePayload();
        $cache = $this->cache();
        $producer = function () use (&$calls, $payload): array {
            $calls++;

            return $payload;
        };

        $readCalls = static function () use (&$calls): int {
            return $calls;
        };

        self::assertSame($payload, $cache->get($producer));
        self::assertSame(1, $readCalls());

        // The recompute rewrote a valid file, so the next read is a hit.
        self::assertSame($payload, $cache->get($producer));
        self::assertSame(1, $readCalls());
    }

    public function testWrongShapeCachePayloadIsMiss(): void
    {
        $wrongShape = [
            'stored_at' => $this->now->getTimestamp(),
            'payload' => [
                'auth_up' => true,
                'online_count' => 7,
                'checked_at' => '2026-12-15T12:00:00Z',
            ],
        ];
        self::assertNotFalse(file_put_contents(
            $this->cacheFilePath(),
            self::encodeJson($wrongShape),
        ));

        $calls = 0;
        $payload = $this->samplePayload();

        $result = $this->cache()->get(function () use (&$calls, $payload): array {
            $calls++;

            return $payload;
        });

        self::assertSame($payload, $result);
        self::assertSame(1, $calls);
    }

    public function testWrongTypeCachePayloadIsMiss(): void
    {
        $wrongType = [
            'stored_at' => $this->now->getTimestamp(),
            'payload' => [
                'auth_up' => true,
                'world_up' => true,
                'online_count' => '7',
                'checked_at' => '2026-12-15T12:00:00Z',
            ],
        ];
        self::assertNotFalse(file_put_contents(
            $this->cacheFilePath(),
            self::encodeJson($wrongType),
        ));

        $calls = 0;
        $payload = $this->samplePayload();

        $result = $this->cache()->get(function () use (&$calls, $payload): array {
            $calls++;

            return $payload;
        });

        self::assertSame($payload, $result);
        self::assertSame(1, $calls);
    }

    public function testProducerExceptionPropagatesAndWritesNothing(): void
    {
        $calls = 0;

        try {
            $this->cache()->get(function () use (&$calls): array {
                $calls++;

                throw new RuntimeException('probe exploded');
            });
            self::fail('Expected the producer exception to propagate.');
        } catch (RuntimeException $exception) {
            self::assertSame('probe exploded', $exception->getMessage());
        }

        self::assertSame(1, $calls);
        self::assertFileDoesNotExist($this->cacheFilePath());
    }

    public function testCacheDirectoryIsCreatedOnWrite(): void
    {
        $nestedDir = $this->tempDir
            . DIRECTORY_SEPARATOR . 'cache'
            . DIRECTORY_SEPARATOR . 'nested';
        $cache = $this->cache($nestedDir);
        $payload = $this->samplePayload();

        $result = $cache->get(static fn (): array => $payload);

        self::assertSame($payload, $result);
        self::assertDirectoryExists($nestedDir);
        self::assertFileExists($nestedDir . DIRECTORY_SEPARATOR . StatusCache::CACHE_FILENAME);

        $calls = 0;
        $cached = $cache->get(function () use (&$calls): array {
            $calls++;

            return $this->samplePayload(99);
        });

        self::assertSame($payload, $cached);
        self::assertSame(0, $calls);
    }

    public function testCacheWriteFailureStillReturnsFreshPayload(): void
    {
        // A directory where the cache file belongs makes the rename fail.
        self::assertTrue(mkdir($this->cacheFilePath()));

        $calls = 0;
        $payload = $this->samplePayload();

        $result = $this->cache()->get(function () use (&$calls, $payload): array {
            $calls++;

            return $payload;
        });

        self::assertSame($payload, $result);
        self::assertSame(1, $calls);

        $entries = scandir($this->tempDir);
        self::assertIsArray($entries);
        // '.' and '..' plus the failed cache directory and the
        // producer lock file.
        self::assertCount(4, $entries);
    }

    public function testDefaultClockWritesCurrentStoredAt(): void
    {
        $cache = new StatusCache($this->tempDir);
        $payload = $this->samplePayload();

        $result = $cache->get(static fn (): array => $payload);

        self::assertSame($payload, $result);

        $decoded = $this->decodeCacheFile($this->cacheFilePath());
        self::assertIsInt($decoded['stored_at']);
        self::assertEqualsWithDelta(time(), $decoded['stored_at'], 2);
    }

    public function testEmptyCacheDirectoryIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new StatusCache('   ');
    }

    public function testNegativeTtlIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new StatusCache($this->tempDir, -1);
    }

    private function cache(?string $cacheDir = null): StatusCache
    {
        return new StatusCache(
            cacheDir: $cacheDir ?? $this->tempDir,
            ttlSeconds: 60,
            clock: fn (): DateTimeImmutable => $this->now,
        );
    }

    /**
     * @return array{auth_up: bool, world_up: bool, online_count: ?int, checked_at: string}
     */
    private function samplePayload(int $onlineCount = 7): array
    {
        return [
            'auth_up' => true,
            'world_up' => true,
            'online_count' => $onlineCount,
            'checked_at' => '2026-12-15T12:00:00Z',
        ];
    }

    private function cacheFilePath(?string $cacheDir = null): string
    {
        return ($cacheDir ?? $this->tempDir) . DIRECTORY_SEPARATOR . StatusCache::CACHE_FILENAME;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function encodeJson(array $data): string
    {
        $encoded = json_encode($data);
        self::assertIsString($encoded);

        return $encoded;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeCacheFile(string $path): array
    {
        $contents = file_get_contents($path);
        self::assertIsString($contents);

        $decoded = json_decode($contents, true);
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
