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
 * The shared answer shape for player tool actions.
 *
 * HTML form posts are redirected back to the tools page with a
 * notice or error code the page turns into a message, because a
 * form post cannot read a JSON answer. API clients keep the JSON
 * answer with the real status.
 */
final class PlayerToolAnswer
{
    public static function wantsHtml(ServerRequestInterface $request): bool
    {
        return str_contains($request->getHeaderLine('Accept'), 'text/html');
    }

    public static function answer(
        ServerRequestInterface $request,
        ResponseInterface $response,
        int $status,
        ?string $errorCode,
        ?ResponseInterface $failure = null,
        ?string $successCode = null,
        ?int $retryAfter = null,
    ): ResponseInterface {
        if (!self::wantsHtml($request)) {
            if ($failure !== null) {
                return $failure;
            }

            if ($retryAfter !== null) {
                return HttpSupport::rateLimitedResponse($response, $retryAfter);
            }

            if ($errorCode !== null) {
                return HttpSupport::jsonResponse($response, $status, ['error' => $errorCode]);
            }

            return HttpSupport::jsonResponse($response, 200, ['status' => 'ok']);
        }

        // Not every tool has a GET route of its own, so every answer
        // lands back on the tools page, which renders all of them.
        if ($errorCode !== null) {
            return $response
                ->withStatus(303)
                ->withHeader('Location', '/tools?error=' . rawurlencode($errorCode));
        }

        return $response
            ->withStatus(303)
            ->withHeader('Location', '/tools?notice=' . rawurlencode((string) $successCode));
    }
}
