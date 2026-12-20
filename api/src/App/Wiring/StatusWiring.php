<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use App\App\Http\StatusHandler;
use App\Status\OnlineCountReaderInterface;
use App\Status\RealmStatusService;
use App\Status\StatusCache;
use App\Status\StreamProber;
use Closure;
use DateTimeImmutable;
use Throwable;

final class StatusWiring
{
    /**
     * @param Closure(): DateTimeImmutable $clock
     */
    public static function cache(string $directory, Closure $clock, int $ttlSeconds = StatusCache::DEFAULT_TTL_SECONDS): ?StatusCache
    {
        $directory = trim($directory);
        if ($directory === '') {
            $directory = '/app/var/log/status-cache';
        }

        try {
            if (is_dir($directory) || @mkdir($directory, 0755, true) || is_dir($directory)) {
                return new StatusCache($directory, $ttlSeconds > 0 ? $ttlSeconds : StatusCache::DEFAULT_TTL_SECONDS, $clock);
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /**
     * @param Closure(): DateTimeImmutable $clock
     */
    public static function handler(
        OnlineCountReaderInterface $onlineCounts,
        ?StatusCache $cache,
        string $realmHost,
        Closure $clock,
        int $authPort = RealmStatusService::DEFAULT_AUTH_PORT,
        int $worldPort = RealmStatusService::DEFAULT_WORLD_PORT,
    ): StatusHandler {
        return new StatusHandler(
            new RealmStatusService(
                host: $realmHost !== '' ? $realmHost : '127.0.0.1',
                prober: new StreamProber(),
                onlineCountReader: $onlineCounts,
                clock: $clock,
                authPort: $authPort,
                worldPort: $worldPort,
            ),
            $cache,
            $clock,
        );
    }
}
