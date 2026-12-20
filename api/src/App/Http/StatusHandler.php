<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Status\RealmStatusService;
use App\Status\StatusCache;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * Public realm status JSON at /status.
 *
 * Always answers 200 with the four-key service payload. A missing
 * service, or any failure from the service or the cache, answers
 * the degraded payload instead: both sides down, no count, and the
 * current UTC time. Hosts, ports and failure detail never reach
 * the response body.
 */
final class StatusHandler
{
    /**
     * @var Closure(): DateTimeImmutable
     */
    private readonly Closure $clock;

    /**
     * @param null|Closure(): DateTimeImmutable $clock Clock for the degraded timestamp, defaults to the current UTC time
     */
    public function __construct(
        private readonly ?RealmStatusService $service = null,
        private readonly ?StatusCache $cache = null,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public function handle(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        // The payload is already server-cached for the status TTL and
        // carries no personal data, so a short public cache is honest.
        return HttpSupport::jsonResponse($response, 200, $this->realmStatus())
            ->withHeader('Cache-Control', 'public, max-age=60');
    }

    /**
     * The same four-key payload the JSON route answers, without the
     * HTTP layer, so HTML pages (the realm landing page) can show
     * one cached view of the realm.
     *
     * @return array{auth_up: bool, world_up: bool, online_count: ?int, checked_at: string}
     */
    public function realmStatus(): array
    {
        if ($this->service === null) {
            return $this->degradedPayload();
        }

        $service = $this->service;

        $cache = $this->cache;

        try {
            if ($cache !== null) {
                $payload = $cache->get(static fn (): array => $service->getStatus());
            } else {
                $payload = $service->getStatus();
            }
        } catch (Throwable) {
            return $this->degradedPayload();
        }

        return $payload;
    }

    /**
     * @return array{auth_up: bool, world_up: bool, online_count: ?int, checked_at: string}
     */
    private function degradedPayload(): array
    {
        return [
            'auth_up' => false,
            'world_up' => false,
            'online_count' => null,
            'checked_at' => $this->degradedCheckedAt(),
        ];
    }

    private function degradedCheckedAt(): string
    {
        try {
            return ($this->clock)()
                ->setTimezone(new DateTimeZone('UTC'))
                ->format('Y-m-d\TH:i:s\Z');
        } catch (Throwable) {
            return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
        }
    }
}
