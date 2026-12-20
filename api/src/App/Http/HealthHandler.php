<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * Liveness and readiness answers for orchestrators.
 *
 * Liveness always answers 200: the process is up. Readiness
 * answers 200 only when both injected probes pass, otherwise
 * 503 with no failure detail in the body.
 */
final class HealthHandler
{
    /**
     * @var Closure(): bool
     */
    private readonly Closure $cmsProbe;

    /**
     * @var Closure(): bool
     */
    private readonly Closure $migrationsProbe;

    /**
     * @param Closure(): bool $cmsProbe Answers whether the CMS database is reachable
     * @param Closure(): bool $migrationsProbe Answers whether the core CMS tables are present
     */
    public function __construct(Closure $cmsProbe, Closure $migrationsProbe)
    {
        $this->cmsProbe = $cmsProbe;
        $this->migrationsProbe = $migrationsProbe;
    }

    public function liveness(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return HttpSupport::jsonResponse($response, 200, ['status' => 'ok']);
    }

    public function readiness(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $ready = $this->runProbe($this->cmsProbe) && $this->runProbe($this->migrationsProbe);

        return HttpSupport::jsonResponse(
            $response,
            $ready ? 200 : 503,
            ['status' => $ready ? 'ready' : 'not_ready'],
        );
    }

    /**
     * @param Closure(): bool $probe
     */
    private function runProbe(Closure $probe): bool
    {
        try {
            return $probe();
        } catch (Throwable) {
            return false;
        }
    }
}
