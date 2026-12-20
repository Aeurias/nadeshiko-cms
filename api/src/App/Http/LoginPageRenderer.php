<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Session\SessionService;
use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Renders the sign-in page, including the failed-sign-in answer.
 *
 * The page is also the failure page: it shows one generic message
 * and keeps the typed username, never saying which part was wrong.
 */
final class LoginPageRenderer
{
    /**
     * @param null|Closure(): list<string> $oauthProvidersProvider
     */
    public function __construct(
        private readonly HttpSupport $http,
        private readonly SessionService $sessions,
        private readonly AuthPageRenderer $pages,
        private readonly ?Closure $oauthProvidersProvider = null,
    ) {
    }

    /**
     * @param array<string, string> $values
     */
    public function render(
        ServerRequestInterface $request,
        ResponseInterface $response,
        ?string $error = null,
        array $values = [],
    ): ResponseInterface {
        // A visitor who still holds a live session cannot complete the
        // sign-in form with the pre-auth pair: the CSRF gate checks the
        // live session's own token first. Hand the form that token so
        // signing in as another account still works, without a
        // redirect that could loop against the profile's own checks.
        $rawSessionToken = $this->http->sessionTokenFromRequest($request);
        $liveSessionToken = $rawSessionToken !== '' && $this->sessions->find($rawSessionToken) !== null
            ? $this->http->sessionCsrfTokenFromRequest($request)
            : '';

        $oauthProviders = $this->oauthProvidersProvider === null ? [] : ($this->oauthProvidersProvider)();

        $data = [
            'oauth_providers' => $oauthProviders,
            'csrf_token' => $liveSessionToken,
            'values' => $values,
        ];
        if ($error !== null) {
            $data['error'] = $error;
        }

        return $this->pages->renderAuthPage($request, $response, 'auth/login.twig', $data);
    }
}
