<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Account\DataExportService;
use App\Session\SessionService;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Self-service data export download at GET /profile/data-export.
 *
 * Requires a signed-in, non-claim-restricted session (through
 * the profile resolver) with a fresh step-up proof (within
 * 300 seconds, measured against the resolver-touched last
 * activity time), matching the sessions-page revoke rule.
 * The export itself contains no secrets (see
 * DataExportService) and is served as a JSON attachment.
 */
final class ProfileDataExportHandler
{
    private const int STEP_UP_MAX_AGE_SECONDS = 300;

    public function __construct(
        private readonly ProfileSessionResolver $resolver,
        private readonly DataExportService $export,
    ) {
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $record = $this->resolver->resolve($request);
        if ($record === null) {
            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        $stepUpAt = $record->stepUpAt;
        $stepUpAge = $stepUpAt === null
            ? null
            : $record->lastActivityAt->getTimestamp() - $stepUpAt->getTimestamp();
        $fresh = $stepUpAge !== null && $stepUpAge >= 0 && $stepUpAge <= self::STEP_UP_MAX_AGE_SECONDS;
        if (!$fresh) {
            if (str_contains($request->getHeaderLine('Accept'), 'text/html')) {
                return $response->withStatus(303)
                    ->withHeader('Location', '/profile/step-up?return=' . rawurlencode('/profile/data-export'));
            }

            return HttpSupport::jsonResponse($response, 403, ['error' => 'step_up_required']);
        }

        return HttpSupport::jsonResponse($response, 200, $this->export->export($record->accountId))
            ->withHeader('Content-Disposition', 'attachment; filename="nadeshiko-data-export.json"')
            ->withHeader('Cache-Control', 'no-store');
    }
}
