<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Status;

/**
 * Advisory producer lock that prevents a TTL stampede.
 *
 * The lock is taken non-blockingly until a two-second deadline; a
 * caller that cannot get it computes unlocked instead of stalling.
 */
final class StatusCacheLock
{
    private const float ACQUIRE_TIMEOUT_SECONDS = 2.0;

    private const int RETRY_DELAY_MICROSECONDS = 10000;

    public function __construct(
        private readonly StatusCachePaths $paths,
    ) {
    }

    /**
     * @return resource|null
     */
    public function acquire()
    {
        if (!$this->paths->ensureDirectoryExists()) {
            return null;
        }

        $lockFile = $this->paths->directory() . DIRECTORY_SEPARATOR . '.realm-status.lock';
        $handle = @fopen($lockFile, 'c');
        if ($handle === false) {
            return null;
        }

        $deadline = microtime(true) + self::ACQUIRE_TIMEOUT_SECONDS;
        while (true) {
            if (flock($handle, LOCK_EX | LOCK_NB)) {
                return $handle;
            }
            if (microtime(true) >= $deadline) {
                fclose($handle);

                return null;
            }
            usleep(self::RETRY_DELAY_MICROSECONDS);
        }
    }

    /**
     * @param resource|null $handle
     */
    public function release($handle): void
    {
        if ($handle !== null) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
