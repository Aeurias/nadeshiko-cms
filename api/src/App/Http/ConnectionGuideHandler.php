<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Player connection guide at /connect.
 *
 * The realmlist host comes from the REALMLIST_HOST environment
 * variable. When it is unset or empty the variable is omitted, so
 * the template's neutral example default applies.
 */
final class ConnectionGuideHandler
{
    public function __construct(
        private readonly AuthPageRenderer $pages,
    ) {
    }

    public function connectPage(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $data = [];
        $realmlistHost = getenv('REALMLIST_HOST');
        if (is_string($realmlistHost) && trim($realmlistHost) !== '') {
            $data['realmlist_host'] = trim($realmlistHost);
        }

        return $this->pages->renderPublicPage($request, $response, 'connection-guide.twig', $data);
    }
}
