<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Armory;

/**
 * The 3D viewer model base URL, parsed once for every consumer.
 *
 * Accepts an http(s) origin with an optional path prefix, for example
 * https://example.com/modelviewer, and drops any query, fragment or
 * trailing slash. Anything else (another scheme, whitespace, a stray
 * CSP directive) is ignored. In local/dev environments the loopback
 * data server is the default, so a local checkout works with no
 * configuration. Production must set ARMORY_MODEL_BASE explicitly.
 */
final class ArmoryViewerConfig
{
    private const string LOCAL_MODEL_BASE = 'http://127.0.0.1:8090';

    public static function base(): string
    {
        $configured = trim((string) getenv('ARMORY_MODEL_BASE'));
        if ($configured !== '') {
            return self::normalise($configured);
        }

        $environment = strtolower(trim((string) getenv('APP_ENV')));

        return in_array($environment, ['local', 'dev'], true) ? self::LOCAL_MODEL_BASE : '';
    }

    /**
     * The origin of base(), for the content security policy's
     * connect-src: scheme, host and port only, without the path.
     */
    public static function origin(): string
    {
        $base = self::base();
        if ($base === '') {
            return '';
        }

        $parsed = parse_url($base);
        $origin = ($parsed['scheme'] ?? '') . '://' . ($parsed['host'] ?? '');
        if (isset($parsed['port'])) {
            $origin .= ':' . $parsed['port'];
        }

        return filter_var($origin, FILTER_VALIDATE_URL) === false ? '' : strtolower($origin);
    }

    private static function normalise(string $configured): string
    {
        if (preg_match('#[\s;\\\\]#', $configured) === 1) {
            return '';
        }

        $parsed = parse_url($configured);
        if ($parsed === false
            || !in_array(strtolower($parsed['scheme'] ?? ''), ['http', 'https'], true)
            || ($parsed['host'] ?? '') === ''
            || isset($parsed['user'])
            || isset($parsed['query'])
            || isset($parsed['fragment'])) {
            return '';
        }

        $origin = strtolower($parsed['scheme'] . '://' . $parsed['host']);
        if (isset($parsed['port'])) {
            $origin .= ':' . $parsed['port'];
        }

        $path = rtrim($parsed['path'] ?? '', '/');

        return $origin . $path;
    }
}
