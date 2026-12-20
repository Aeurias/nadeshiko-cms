<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http\Support;

use App\Auth\CredentialShapeViolation;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Extraction helpers for form values and request metadata.
 *
 * Stateless reads from the parsed body, the raw body and the
 * server params, shared by every handler so no flow parses a
 * request differently. clientIp and userAgent live here as the
 * other request extractions; rate-limit identifier normalisation
 * stays with RateLimitGate, and session cookie reads stay with
 * CsrfGate.
 */
final class FormValues
{
    /**
     * @param array<string, mixed> $values
     */
    public static function stringValue(array $values, string $key): string
    {
        $value = $values[$key] ?? null;

        return is_string($value) ? $value : '';
    }

    /**
     * @param list<CredentialShapeViolation> $violations
     * @return list<string>
     */
    public static function violationCodes(array $violations): array
    {
        return array_map(
            static fn (CredentialShapeViolation $violation): string => $violation->value,
            $violations,
        );
    }

    public const string DEFAULT_SAFE_RETURN_PATH = '/';

    /**
     * Client IP for rate-limit buckets and audit records.
     *
     * REMOTE_ADDR is the direct peer. X-Forwarded-For is honoured
     * only when that peer is a trusted proxy: the chain is then
     * walked right-to-left, trusted hops are skipped and the first
     * untrusted hop is the client, so a spoofed leftmost entry
     * cannot claim another bucket. An empty trusted list (the
     * default) returns REMOTE_ADDR unchanged, exactly as before.
     * X-Real-IP is ignored. Entries that are not valid IPs are
     * ignored, as are invalid trusted-proxy entries.
     *
     * @param list<string> $trustedProxies exact IPs or IPv4 CIDRs; IPv6 matches exactly only
     */
    public static function clientIp(ServerRequestInterface $request, array $trustedProxies = []): string
    {
        $remoteAddr = self::remoteAddr($request);
        if ($remoteAddr === '' || $trustedProxies === []) {
            return $remoteAddr;
        }

        if (!self::isTrustedProxy($remoteAddr, $trustedProxies)) {
            return $remoteAddr;
        }

        $forwarded = self::validForwardedIps($request->getHeaderLine('X-Forwarded-For'));
        if ($forwarded === []) {
            return $remoteAddr;
        }

        $lastIndex = count($forwarded) - 1;
        for ($index = $lastIndex; $index >= 0; $index--) {
            if (!self::isTrustedProxy($forwarded[$index], $trustedProxies)) {
                return $forwarded[$index];
            }
        }

        // Every hop is trusted: the leftmost entry is the client
        // the outermost trusted proxy reported.
        return $forwarded[0];
    }

    /**
     * A local return path for post-login redirects, or the default
     * when the candidate is not a safe local path. Anything that
     * could leave this origin (protocol-relative, absolute URL,
     * backslash tricks), carry response-splitting control
     * characters, or overflow a Location header falls back.
     */
    public static function safeReturnPath(?string $candidate): string
    {
        if ($candidate === null || $candidate === '' || strlen($candidate) > 2048) {
            return self::DEFAULT_SAFE_RETURN_PATH;
        }

        if ($candidate[0] !== '/') {
            return self::DEFAULT_SAFE_RETURN_PATH;
        }

        $secondChar = $candidate[1] ?? '';
        if ($secondChar === '/' || $secondChar === '\\') {
            return self::DEFAULT_SAFE_RETURN_PATH;
        }

        if (str_contains($candidate, '\\') || str_contains($candidate, '://')) {
            return self::DEFAULT_SAFE_RETURN_PATH;
        }

        // A preg error (invalid UTF-8) also rejects: !== 0 covers it.
        if (preg_match('/\p{Cc}/u', $candidate) !== 0) {
            return self::DEFAULT_SAFE_RETURN_PATH;
        }

        return $candidate;
    }

    private static function remoteAddr(ServerRequestInterface $request): string
    {
        $value = $request->getServerParams()['REMOTE_ADDR'] ?? null;

        return is_string($value) ? trim($value) : '';
    }

    /**
     * @return list<string>
     */
    private static function validForwardedIps(string $header): array
    {
        $ips = [];
        foreach (explode(',', $header) as $entry) {
            $entry = trim($entry);
            if ($entry !== '' && filter_var($entry, FILTER_VALIDATE_IP) !== false) {
                $ips[] = $entry;
            }
        }

        return $ips;
    }

    /**
     * @param list<string> $trustedProxies
     */
    private static function isTrustedProxy(string $ip, array $trustedProxies): bool
    {
        foreach ($trustedProxies as $trustedProxy) {
            $trustedProxy = trim($trustedProxy);
            if ($trustedProxy === '' || $trustedProxy === '0.0.0.0/0' || $trustedProxy === '::/0') {
                continue;
            }

            if (str_contains($trustedProxy, '/')) {
                if (self::ipv4InCidr($ip, $trustedProxy)) {
                    return true;
                }

                continue;
            }

            if (filter_var($trustedProxy, FILTER_VALIDATE_IP) === false) {
                continue;
            }

            if (self::sameIp($ip, $trustedProxy)) {
                return true;
            }
        }

        return false;
    }

    private static function ipv4InCidr(string $ip, string $cidr): bool
    {
        $parts = explode('/', $cidr);
        if (count($parts) !== 2) {
            return false;
        }

        [$network, $prefixString] = $parts;
        if (filter_var($network, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }

        if ($prefixString === '' || !ctype_digit($prefixString)) {
            return false;
        }

        $prefix = (int) $prefixString;
        if ($prefix < 1 || $prefix > 32) {
            return false;
        }

        $mask = (0xFFFFFFFF << (32 - $prefix)) & 0xFFFFFFFF;

        return (self::ipv4ToInt($ip) & $mask) === (self::ipv4ToInt($network) & $mask);
    }

    private static function ipv4ToInt(string $ip): int
    {
        $long = ip2long($ip);

        return $long === false ? 0 : $long & 0xFFFFFFFF;
    }

    private static function sameIp(string $left, string $right): bool
    {
        $leftPacked = inet_pton($left);
        $rightPacked = inet_pton($right);
        if ($leftPacked !== false && $rightPacked !== false) {
            return $leftPacked === $rightPacked;
        }

        return $left === $right;
    }

    public static function userAgent(ServerRequestInterface $request): string
    {
        $userAgent = $request->getHeaderLine('User-Agent');
        if ($userAgent === '') {
            $serverValue = $request->getServerParams()['HTTP_USER_AGENT'] ?? null;
            $userAgent = is_string($serverValue) ? $serverValue : '';
        }

        if (!mb_check_encoding($userAgent, 'UTF-8')) {
            return '';
        }

        return mb_substr($userAgent, 0, 255, 'UTF-8');
    }

    /**
     * @return array<string, mixed>
     */
    public function formValues(ServerRequestInterface $request): array
    {
        $parsed = $request->getParsedBody();
        if (is_array($parsed)) {
            return $parsed;
        }

        $rawBody = (string) $request->getBody();
        if ($rawBody === '') {
            return [];
        }

        if (str_contains($request->getHeaderLine('Content-Type'), 'application/json')) {
            $decoded = json_decode($rawBody, true);

            return is_array($decoded) ? $decoded : [];
        }

        parse_str($rawBody, $parsedValues);
        $values = [];
        foreach ($parsedValues as $key => $value) {
            $values[(string) $key] = $value;
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $values
     */
    public function confirmationMismatch(array $values, string $password): bool
    {
        if (!array_key_exists('password_confirmation', $values)) {
            return false;
        }

        return self::stringValue($values, 'password_confirmation') !== $password;
    }
}
