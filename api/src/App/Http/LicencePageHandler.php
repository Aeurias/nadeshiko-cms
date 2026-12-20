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
 * Public licence and source page at /licence.
 *
 * This page carries the information to the public required by
 * EUPL Article 11 for a website deployment: the licence, the
 * licensor, and how to obtain, store and reproduce them. The
 * source repository URL comes from deployment wiring, so the
 * template never hardcodes a repository address.
 */
final class LicencePageHandler
{
    public function __construct(
        private readonly AuthPageRenderer $pages,
        private readonly string $sourceRepoUrl,
    ) {
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->pages->renderPublicPage($request, $response, 'legal/licence.twig', [
            'source_repo_url' => $this->sourceRepoUrl,
        ]);
    }
}
