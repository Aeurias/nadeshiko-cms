<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use App\Auth\OAuth\SteamOpenIdProvider;

final class SteamProviderWiring
{
    public static function create(string $realm, string $returnTo): SteamOpenIdProvider
    {
        $transport = static function (string $url, array $fields): ?string {
            $context = stream_context_create([
                'http' => [
                    'method' => 'POST',
                    'header' => "Content-type: application/x-www-form-urlencoded\r\n",
                    'content' => http_build_query($fields),
                    'timeout' => 5.0,
                    'ignore_errors' => true,
                ],
            ]);
            $body = file_get_contents($url, false, $context);

            return is_string($body) && $body !== '' ? $body : null;
        };

        return new SteamOpenIdProvider($realm, $returnTo, $transport);
    }
}
