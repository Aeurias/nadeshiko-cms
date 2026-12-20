<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use App\Auth\TokenService;
use App\Session\CsrfService;
use App\Session\SessionRepositoryInterface;
use App\Session\SessionService;
use App\Settings\SiteSettingsService;
use Closure;
use DateTimeImmutable;

final class SessionWiring
{
    /**
     * @param Closure(): DateTimeImmutable $clock
     * @param Closure(string): string $environmentValue
     * @return array{sessionService: SessionService, csrfService: CsrfService, tokenService: TokenService}
     */
    public static function create(
        SessionRepositoryInterface $sessionRepository,
        SiteSettingsService $settings,
        Closure $clock,
        Closure $environmentValue,
        bool $isProduction,
    ): array {
        return [
            'sessionService' => new SessionService(
                $sessionRepository,
                $clock,
                null,
                $settings->getInt('session.idle_seconds', null),
                $settings->getInt('session.absolute_seconds', null),
            ),
            'csrfService' => new CsrfService(
                static fn (): string => $environmentValue('APP_KEY'),
                requireConfiguredKey: $isProduction,
            ),
            'tokenService' => new TokenService($clock),
        ];
    }
}
