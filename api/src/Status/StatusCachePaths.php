<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Status;

use InvalidArgumentException;

/**
 * Filesystem locations for the realm status cache.
 *
 * The directory is normalised once: trailing separators are trimmed,
 * and a directory that becomes empty is the filesystem root. Directory
 * creation is best effort and reports whether the directory is usable.
 */
final class StatusCachePaths
{
    public const string CACHE_FILENAME = 'realm-status.json';

    public function __construct(
        private readonly string $cacheDir,
    ) {
        if (trim($this->cacheDir) === '') {
            throw new InvalidArgumentException('Cache directory must not be empty.');
        }
    }

    public function directory(): string
    {
        $directory = rtrim($this->cacheDir, DIRECTORY_SEPARATOR);

        return $directory === '' ? DIRECTORY_SEPARATOR : $directory;
    }

    public function cacheFile(): string
    {
        return $this->directory() . DIRECTORY_SEPARATOR . self::CACHE_FILENAME;
    }

    public function ensureDirectoryExists(): bool
    {
        $directory = $this->directory();
        if (is_dir($directory)) {
            return true;
        }
        if (file_exists($directory)) {
            return false;
        }
        if (@mkdir($directory, 0755, true)) {
            return true;
        }

        return is_dir($directory);
    }
}
