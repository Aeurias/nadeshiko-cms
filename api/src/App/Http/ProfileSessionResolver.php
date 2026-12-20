<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Session\SessionRecord;
use App\Session\SessionService;
use App\Auth\WebsiteBanRepositoryInterface;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Shared signed-in session lookup for the profile pages.
 *
 * Resolving through touch() slides the idle expiry on page views,
 * capped at the absolute expiry, so ordinary profile browsing
 * counts as activity. An expired or unknown token resolves to
 * null, which every caller answers as unauthenticated. A
 * claim-restricted session also resolves to null: profile pages
 * stay unavailable until the email claim completes.
 */
final class ProfileSessionResolver
{
    public function __construct(
        private readonly SessionService $sessions,
        private readonly HttpSupport $http,
        private readonly ?WebsiteBanRepositoryInterface $bans = null,
    ) {
    }

    public function resolve(ServerRequestInterface $request): ?SessionRecord
    {
        $token = $this->http->sessionTokenFromRequest($request);
        if ($token === '' || $this->sessions->find($token) === null) {
            return null;
        }

        $record = $this->sessions->touch($token);
        if ($record !== null && $record->claimRestricted) {
            return null;
        }

        if ($record !== null
            && $this->bans !== null
            && $this->bans->isBanned($record->accountId, new DateTimeImmutable('now', new DateTimeZone('UTC')))) {
            return null;
        }

        return $record;
    }
}
