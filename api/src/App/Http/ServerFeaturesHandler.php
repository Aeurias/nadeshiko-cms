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
 * Public server features page at /features.
 */
final class ServerFeaturesHandler
{
    public function __construct(
        private readonly AuthPageRenderer $pages,
    ) {
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->pages->renderPublicPage($request, $response, 'features.twig', []);
    }
}
