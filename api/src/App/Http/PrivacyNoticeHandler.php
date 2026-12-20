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
 * Public privacy notice at /privacy.
 *
 * The template is a deployment-editable default. No session is
 * required and no template variables are needed.
 */
final class PrivacyNoticeHandler
{
    public function __construct(
        private readonly AuthPageRenderer $pages,
    ) {
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->pages->renderPublicPage($request, $response, 'legal/privacy.twig', []);
    }
}
