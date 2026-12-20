<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Status;

use Throwable;

/**
 * Atomic file storage for the status cache.
 *
 * Writers use a unique temporary file in the cache directory, write it
 * under LOCK_EX, fflush, unlock, then rename it over the cache file.
 * Readers only ever open the renamed file, so they never see a partial
 * payload. Every failure is best effort: a read returns null and a
 * write leaves the old file untouched.
 */
final class StatusCacheFileStore
{
    public function __construct(
        private readonly StatusCachePaths $paths,
        private readonly StatusCacheEntryCodec $codec,
    ) {
    }

    public function readContents(): ?string
    {
        $cacheFile = $this->paths->cacheFile();
        clearstatcache(true, $cacheFile);
        if (!is_file($cacheFile)) {
            return null;
        }
        $contents = @file_get_contents($cacheFile);
        if ($contents === false || $contents === '') {
            return null;
        }

        return $contents;
    }

    /**
     * @param array{auth_up: bool, world_up: bool, online_count: ?int, checked_at: string} $payload
     */
    public function write(array $payload, int $storedAt): void
    {
        if (!$this->paths->ensureDirectoryExists()) {
            return;
        }

        $json = $this->codec->encode($payload, $storedAt);
        if ($json === null) {
            return;
        }

        $temporaryFile = $this->temporaryFilePath();
        if ($temporaryFile === null) {
            return;
        }

        if (!$this->writeTemporaryFile($temporaryFile, $json)) {
            return;
        }

        $this->replaceCacheFile($temporaryFile, $storedAt);
    }

    private function temporaryFilePath(): ?string
    {
        try {
            $suffix = bin2hex(random_bytes(8));
        } catch (Throwable) {
            return null;
        }

        return $this->paths->directory() . DIRECTORY_SEPARATOR . '.realm-status-' . $suffix . '.tmp';
    }

    private function writeTemporaryFile(string $temporaryFile, string $contents): bool
    {
        $handle = @fopen($temporaryFile, 'xb');
        if ($handle === false) {
            return false;
        }
        $locked = flock($handle, LOCK_EX);
        $written = $locked && $this->writeAll($handle, $contents);
        $flushed = $written && fflush($handle);
        flock($handle, LOCK_UN);
        fclose($handle);
        if (!$flushed) {
            @unlink($temporaryFile);
        }

        return $flushed;
    }

    /**
     * @param resource $handle
     */
    private function writeAll($handle, string $contents): bool
    {
        $offset = 0;
        $length = strlen($contents);
        while ($offset < $length) {
            $written = fwrite($handle, substr($contents, $offset));
            if ($written === false || $written === 0) {
                return false;
            }
            $offset += $written;
        }

        return true;
    }

    private function replaceCacheFile(string $temporaryFile, int $storedAt): void
    {
        $destination = $this->paths->cacheFile();
        if (!@rename($temporaryFile, $destination)) {
            @unlink($temporaryFile);

            return;
        }
        @touch($destination, $storedAt);
        clearstatcache(true, $destination);
    }
}
