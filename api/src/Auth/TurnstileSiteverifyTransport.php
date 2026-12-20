<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth;

use Closure;

/**
 * Production siteverify transport: a form-encoded POST over PHP streams.
 *
 * The response status comes from the HTTP response headers, so an
 * error page is reported with its real status instead of being
 * mistaken for a 200 with a non-JSON body. A failed request is
 * reported as status 0 with an empty body, which fails closed.
 * Tests must not call this transport.
 */
final class TurnstileSiteverifyTransport
{
    /**
     * @return Closure(string, array<string, string>, int): array{status: int, body: string}
     */
    public static function streamTransport(): Closure
    {
        return static function (string $url, array $fields, int $timeoutSeconds): array {
            $context = stream_context_create([
                'http' => [
                    'method' => 'POST',
                    'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
                    'content' => http_build_query($fields, '', '&'),
                    'timeout' => $timeoutSeconds,
                    'ignore_errors' => true,
                ],
            ]);

            $body = file_get_contents($url, false, $context);
            if (!is_string($body)) {
                return ['status' => 0, 'body' => ''];
            }

            return [
                'status' => self::statusFromResponseHeaders(http_get_last_response_headers() ?? []),
                'body' => $body,
            ];
        };
    }

    /**
     * @param list<string> $responseHeaders
     */
    private static function statusFromResponseHeaders(array $responseHeaders): int
    {
        $status = 0;
        foreach ($responseHeaders as $header) {
            if (preg_match('#\AHTTP/\S+\s+(\d{3})#', $header, $matches) === 1) {
                $status = (int) $matches[1];
            }
        }

        return $status;
    }
}
