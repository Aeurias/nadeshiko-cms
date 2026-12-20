<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Auth\OAuth\OAuthStateService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * OAuth cookie headers and the answers shared by every failure.
 *
 * The generic failure page deliberately carries no provider name,
 * code or error detail, and always expires the state cookie.
 */
final class OAuthResponses
{
    public function __construct(
        private readonly AuthPageRenderer $pages,
        private readonly string $stateCookieName,
    ) {
    }

    public function stateCookie(string $state): string
    {
        return $this->stateCookieName . '=' . $state
            . '; Path=/; Secure; HttpOnly; SameSite=Lax; Max-Age=' . OAuthStateService::TTL_SECONDS;
    }

    private function expiredStateCookie(): string
    {
        return $this->stateCookieName . '='
            . '; Expires=Thu, 01 Jan 1970 00:00:00 GMT'
            . '; Path=/; Secure; HttpOnly; SameSite=Lax; Max-Age=0';
    }

    public function genericFailure(
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): ResponseInterface {
        $rendered = $this->pages->renderPublicPage($request, $response, 'auth/message.twig', [
            'heading' => 'Sign-in not completed',
            'message' => 'Sign-in was not completed. Please sign in with your password, or start again.',
        ]);

        return $rendered->withAddedHeader('Set-Cookie', $this->expiredStateCookie());
    }

    public function redirectTo(ResponseInterface $response, string $destination): ResponseInterface
    {
        return $response
            ->withHeader('Location', $destination)
            ->withStatus(303)
            ->withAddedHeader('Set-Cookie', $this->expiredStateCookie());
    }
}
