<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Armory;

/**
 * The 3D viewer model origin, parsed once for every consumer.
 *
 * Only a bare http(s) origin is accepted (no path, query or extra CSP
 * directives); anything else is ignored. In local/dev environments the
 * loopback data server is the default, so a local checkout works with
 * no configuration. Production must set ARMORY_MODEL_BASE explicitly.
 */
final class ArmoryViewerConfig
{
    private const string LOCAL_MODEL_BASE = 'http://127.0.0.1:8090';

    public static function base(): string
    {
        $configured = trim((string) getenv('ARMORY_MODEL_BASE'));
        if ($configured !== '') {
            return preg_match('#\Ahttps?://[A-Za-z0-9.\-]+(:\d{1,5})?\z#i', $configured) === 1
                ? strtolower($configured)
                : '';
        }

        $environment = strtolower(trim((string) getenv('APP_ENV')));

        return in_array($environment, ['local', 'dev'], true) ? self::LOCAL_MODEL_BASE : '';
    }
}
