<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Armory;

/**
 * On-disk index cache for the armory DBC reader.
 *
 * Entries live in a private directory (created 0700, owner-checked,
 * never a symlink), keyed by file path, mtime and size, and are loaded
 * with allowed_classes disabled so a poisoned file can only ever
 * produce wrong rows, never code execution. When the directory is not
 * provably private the cache is skipped and indexes stay in memory.
 */
final class ArmoryDbcCache
{
    private const int CACHE_LIFETIME = 604800;

    private const int MAX_ENTRIES = 10000;

    private const string CACHE_DIRECTORY = 'nadeshiko-armory-cache';

    /** Bump when the stored row shape changes; old entries then miss. */
    private const int FORMAT_VERSION = 2;

    public function __construct(
        private readonly ?string $cacheDirectory = null,
        private readonly int $maxEntries = self::MAX_ENTRIES,
    ) {
    }

    public function path(string $path, string $key): ?string
    {
        $cacheDir = $this->cacheDirectory
            ?? rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . self::CACHE_DIRECTORY;
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0700);
        }
        clearstatcache(true, $cacheDir);
        $dirStat = @stat($cacheDir);
        $currentUser = function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
        if (!is_dir($cacheDir) || is_link($cacheDir) || $dirStat === false
            || $dirStat['uid'] !== $currentUser || ($dirStat['mode'] & 0077) !== 0) {
            return null;
        }

        clearstatcache(true, $path);
        $stat = @stat($path);

        return $stat === false ? null : $cacheDir . DIRECTORY_SEPARATOR . sha1(self::FORMAT_VERSION . '|' . $key . '|' . $path . '|' . $stat['mtime'] . '|' . $stat['size']) . '.ser';
    }

    /**
     * @return array<int, array<string, int|string>>|null
     */
    public function read(string $cachePath): ?array
    {
        if (!is_file($cachePath) || is_link($cachePath)) {
            return null;
        }

        $contents = @file_get_contents($cachePath);
        $stored = $contents === false ? false : @unserialize($contents, ['allowed_classes' => false]);
        if (!self::isRowIndex($stored)) {
            return null;
        }

        // Refresh the modification time so eviction keeps recently
        // used rows instead of the most recently written ones.
        @touch($cachePath);

        return $stored;
    }

    /**
     * @param array<int, array<string, int|string>> $index
     */
    public function write(string $cachePath, array $index, bool $prune = true): void
    {
        $temporary = $cachePath . '.tmp-' . getmypid() . '-' . bin2hex(random_bytes(8));
        if (@file_put_contents($temporary, serialize($index)) === false) {
            return;
        }
        @chmod($temporary, 0600);
        if (DIRECTORY_SEPARATOR === '\\' && is_file($cachePath) && !is_link($cachePath)) {
            @unlink($cachePath);
        }
        if (!@rename($temporary, $cachePath)) {
            @unlink($temporary);

            return;
        }

        if ($prune) {
            $this->pruneDirectory(dirname($cachePath));
        }
    }

    private function pruneDirectory(string $directory): void
    {
        $entries = glob($directory . DIRECTORY_SEPARATOR . '*.ser');
        $entrySet = array_fill_keys(is_array($entries) ? $entries : [], true);
        $temporary = glob($directory . DIRECTORY_SEPARATOR . '*.tmp-*');
        $expiry = time() - self::CACHE_LIFETIME;
        $kept = [];
        foreach ([...array_keys($entrySet), ...(is_array($temporary) ? $temporary : [])] as $file) {
            $mtime = @filemtime($file);
            if ($mtime !== false && $mtime < $expiry) {
                @unlink($file);
            } elseif (isset($entrySet[$file])) {
                $kept[$file] = $mtime === false ? 0 : $mtime;
            }
        }
        asort($kept);
        $limit = max(1, $this->maxEntries);
        foreach (array_slice(array_keys($kept), 0, max(0, count($kept) - $limit), true) as $stale) {
            @unlink($stale);
        }
    }

    /**
     * Spot-check the shape instead of walking every row, so cache hits
     * stay O(1): the payload is our own and the first row rejects
     * corruption.
     *
     * @phpstan-assert-if-true array<int, array<string, int|string>> $value
     */
    private static function isRowIndex(mixed $value): bool
    {
        if (!is_array($value)) {
            return false;
        }
        if ($value === []) {
            return true;
        }

        $key = array_key_first($value);
        if (!is_int($key) || !is_array($row = $value[$key])) {
            return false;
        }

        foreach ($row as $cell) {
            if (!is_int($cell) && !is_string($cell)) {
                return false;
            }
        }

        return true;
    }
}
