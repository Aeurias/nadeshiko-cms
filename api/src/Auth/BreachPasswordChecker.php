<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

/**
 * Breached-password screening with the Have I Been Pwned (HIBP)
 * k-anonymity range API.
 *
 * Only the first 5 characters of the uppercase SHA-1 hash are sent
 * to the range endpoint. The full hash and the password itself
 * never leave this process. The range response
 * lists `SUFFIX:COUNT` pairs, and the password is breached when
 * the suffix matching this password has a count above zero.
 *
 * Screening fails open: a transport failure, an empty body, a
 * malformed body, or a thrown transport error all report the
 * password as not breached. The length and shape rules in
 * PasswordPolicy still apply, so a screening outage never blocks
 * registration on its own. Successful fetches are cached per
 * prefix in memory until the TTL expires; failed fetches are not
 * cached, so the next check retries the range endpoint.
 */
final class BreachPasswordChecker
{
    public const string RANGE_URL_PREFIX = 'https://api.pwnedpasswords.com/range/';

    public const int DEFAULT_CACHE_TTL_SECONDS = 300;

    private const int MAX_CACHE_ENTRIES = 1024;

    /**
     * @var Closure(string): ?string
     */
    private readonly Closure $transport;

    /**
     * @var Closure(): DateTimeImmutable
     */
    private readonly Closure $clock;

    /**
     * @var array<string, array{expires_at: int, counts_by_suffix: array<string, int>}>
     */
    private array $cache = [];

    /**
     * @param Closure(string): ?string          $transport        Returns the range response body for a URL, or null on failure
     * @param null|Closure(): DateTimeImmutable $clock            Clock for cache freshness, defaults to the current UTC time
     * @param int                               $cacheTtlSeconds  Seconds a successful range fetch stays cached
     */
    public function __construct(
        Closure $transport,
        ?Closure $clock = null,
        private readonly int $cacheTtlSeconds = self::DEFAULT_CACHE_TTL_SECONDS,
    ) {
        if ($this->cacheTtlSeconds < 0) {
            throw new InvalidArgumentException('Breach cache TTL must not be negative.');
        }

        $this->transport = $transport;
        $this->clock = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public function isBreached(string $password): bool
    {
        if ($password === '') {
            return false;
        }

        $hash = strtoupper(sha1($password));
        $prefix = substr($hash, 0, 5);
        $suffix = substr($hash, 5);
        unset($password, $hash);

        $countsBySuffix = $this->countsBySuffixForPrefix($prefix);
        if ($countsBySuffix === null) {
            return false;
        }

        return ($countsBySuffix[$suffix] ?? 0) > 0;
    }

    /**
     * Production transport: a GET over PHP streams.
     *
     * A completed request returns the range body, and a failed
     * request returns null, which the checker treats as a
     * screening outage and fails open. Tests must not call this
     * transport.
     *
     * @return Closure(string): ?string
     */
    public static function streamTransport(float $timeoutSeconds = 3.0): Closure
    {
        return static function (string $url) use ($timeoutSeconds): ?string {
            $context = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'timeout' => $timeoutSeconds,
                ],
            ]);

            $body = file_get_contents($url, false, $context);

            return is_string($body) && $body !== '' ? $body : null;
        };
    }

    /**
     * @return null|array<string, int>
     */
    private function countsBySuffixForPrefix(string $prefix): ?array
    {
        $cached = $this->readCachedCounts($prefix);
        if ($cached !== null) {
            return $cached;
        }

        $body = $this->fetchRangeBody($prefix);
        if ($body === null) {
            return null;
        }

        $countsBySuffix = self::parseRangeBody($body);
        if ($countsBySuffix === null) {
            return null;
        }

        if (count($this->cache) >= self::MAX_CACHE_ENTRIES) {
            unset($this->cache[array_key_first($this->cache)]);
        }

        $this->cache[$prefix] = [
            'expires_at' => ($this->clock)()->getTimestamp() + $this->cacheTtlSeconds,
            'counts_by_suffix' => $countsBySuffix,
        ];

        return $countsBySuffix;
    }

    private function fetchRangeBody(string $prefix): ?string
    {
        try {
            $body = ($this->transport)(self::RANGE_URL_PREFIX . $prefix);
        } catch (Throwable) {
            return null;
        }

        return is_string($body) && $body !== '' ? $body : null;
    }

    /**
     * @return null|array<string, int>
     */
    private function readCachedCounts(string $prefix): ?array
    {
        $entry = $this->cache[$prefix] ?? null;
        if ($entry === null) {
            return null;
        }

        if ($entry['expires_at'] <= ($this->clock)()->getTimestamp()) {
            unset($this->cache[$prefix]);

            return null;
        }

        return $entry['counts_by_suffix'];
    }

    /**
     * @return null|array<string, int> Null when the body held no
     * well-formed line at all (treated as a fetch failure, never
     * cached as an empty range).
     */
    private static function parseRangeBody(string $body): ?array
    {
        $countsBySuffix = [];
        $lines = preg_split('/\r\n|\r|\n/', $body);
        if ($lines === false) {
            return null;
        }

        foreach ($lines as $line) {
            $parts = explode(':', trim($line), 2);
            if (count($parts) !== 2) {
                continue;
            }

            $suffix = strtoupper(trim($parts[0]));
            $countText = trim($parts[1]);
            if ($suffix === '' || !ctype_digit($countText)) {
                continue;
            }

            $countsBySuffix[$suffix] = (int) $countText;
        }

        return $countsBySuffix === [] ? null : $countsBySuffix;
    }
}
