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

/**
 * Sixty-second file cache for realm status payloads.
 *
 * Freshness is decided from the entry's `stored_at` against the
 * injected clock: an age below the TTL is fresh, an age at or beyond
 * the TTL is stale, and a `stored_at` in the future is treated as
 * stale. On write the file mtime is set to `stored_at`, so mtime plus
 * TTL gives the same expiry for files written here. The stored
 * timestamp stays authoritative because copying or touching a file
 * changes its mtime, not its content.
 *
 * Cache problems on read never throw: StatusCacheEntryCodec turns a
 * missing, unreadable, corrupt, wrong-shape or stale entry into a
 * miss. Writes are best effort: StatusCacheFileStore returns the fresh
 * payload even when the directory, temporary file or rename fails. A
 * producer payload with the wrong shape is returned as produced, but
 * it is not cached.
 *
 * If the producer throws, the exception propagates and nothing is
 * written, so a failed probe is never cached as a status.
 *
 * get() holds an advisory lock across the re-check, compute and write,
 * so a TTL stampede computes once; if the lock cannot be taken quickly
 * the caller computes unlocked rather than stalling.
 */
final class StatusCache
{
    public const string CACHE_FILENAME = StatusCachePaths::CACHE_FILENAME;

    public const int DEFAULT_TTL_SECONDS = 60;

    /** @var Closure(): DateTimeImmutable */
    private readonly Closure $clock;

    private readonly StatusCachePaths $paths;

    private readonly StatusCacheEntryCodec $codec;

    private readonly StatusCacheFileStore $files;

    private readonly StatusCacheLock $lock;

    /** @param null|Closure(): DateTimeImmutable $clock Clock for freshness, defaults to the current UTC time */
    public function __construct(
        string $cacheDir,
        private readonly int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
        ?Closure $clock = null,
    ) {
        $this->paths = new StatusCachePaths($cacheDir);
        if ($this->ttlSeconds < 0) {
            throw new InvalidArgumentException('Cache TTL must not be negative.');
        }
        $this->clock = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $this->codec = new StatusCacheEntryCodec();
        $this->files = new StatusCacheFileStore($this->paths, $this->codec);
        $this->lock = new StatusCacheLock($this->paths);
    }

    /**
     * @param callable(): array{auth_up: bool, world_up: bool, online_count: ?int, checked_at: string} $producer
     * @return array{auth_up: bool, world_up: bool, online_count: ?int, checked_at: string}
     */
    public function get(callable $producer): array
    {
        $entry = $this->readCacheEntry();
        if ($entry !== null && $this->isFreshStoredAt($entry['stored_at'])) {
            return $entry['payload'];
        }

        $lock = $this->lock->acquire();
        try {
            $reread = $this->readCacheEntry();
            if ($reread !== null && $this->isFreshStoredAt($reread['stored_at'])) {
                return $reread['payload'];
            }

            $fresh = $producer();
            $validated = $this->codec->payload($fresh);
            if ($validated !== null) {
                $this->files->write($validated, ($this->clock)()->getTimestamp());
            }

            return $fresh;
        } finally {
            $this->lock->release($lock);
        }
    }

    /**
     * @return null|array{payload: array{auth_up: bool, world_up: bool, online_count: ?int, checked_at: string}, stored_at: int}
     */
    private function readCacheEntry(): ?array
    {
        $contents = $this->files->readContents();
        if ($contents === null) {
            return null;
        }

        return $this->codec->entryFromContents($contents);
    }

    private function isFreshStoredAt(int $storedAt): bool
    {
        $age = ($this->clock)()->getTimestamp() - $storedAt;

        return $age >= 0 && $age < $this->ttlSeconds;
    }
}
