<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth\OAuth;

use Closure;
use DateTimeImmutable;
use LogicException;

/**
 * Stateless, signed OAuth state values.
 *
 * issue() mints a random 32-byte token with a ten-minute
 * expiry and a PKCE code verifier, seals 'token:expiry:verifier'
 * with sodium_crypto_secretbox under a key derived from the
 * configured key, base64url-encodes the nonce and ciphertext,
 * and appends an HMAC-SHA256 hex MAC over that encoded segment.
 * verify() splits off the MAC at the last dot, compares it with
 * hash_equals(), opens the sealed payload, then checks the
 * decoded token is 64 hex characters and the expiry is still in
 * the future. Sealing keeps the verifier out of the browser-visible
 * state while the design stays stateless.
 *
 * Unlike CsrfService there is no per-process ephemeral
 * fallback: an empty key throws LogicException and fails
 * closed. An ephemeral key would still verify within one
 * process, but OAuth callbacks can land on any worker, and a
 * silently weaker key in production would be far worse than
 * a loud configuration error. Wiring must pass the configured
 * APP_KEY.
 *
 * The value is not single-use server-side; the handler binds
 * it to the browser with the state cookie and clears that
 * cookie after the callback, and the ten-minute expiry bounds
 * replay.
 */
final class OAuthStateService
{
    public const int TTL_SECONDS = 600;

    private const string ENCRYPTION_KEY_CONTEXT = 'nadeshiko-oauth-state-encryption-v1';

    /**
     * @var Closure(): string
     */
    private readonly Closure $keyProvider;

    /**
     * @var Closure(): DateTimeImmutable
     */
    private readonly Closure $clock;

    /**
     * @param Closure(): string $keyProvider
     * @param null|Closure(): DateTimeImmutable $clock
     */
    public function __construct(Closure $keyProvider, ?Closure $clock = null)
    {
        $this->keyProvider = $keyProvider;
        $this->clock = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable();
    }

    public function issue(): string
    {
        return $this->issuePair()['state'];
    }

    /**
     * Mint a state together with its PKCE code verifier. The
     * verifier rides sealed inside the signed payload (cookie-bound,
     * HttpOnly, ten-minute expiry) so the token exchange can
     * present it without server-side storage, while anyone holding
     * only the state cannot read it.
     *
     * @return array{state: string, codeVerifier: string}
     */
    public function issuePair(): array
    {
        $codeVerifier = self::base64UrlEncode(random_bytes(32));
        $payload = bin2hex(random_bytes(32)) . ':' . ($this->now()->getTimestamp() + self::TTL_SECONDS) . ':' . $codeVerifier;
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $sealedPayload = $nonce . sodium_crypto_secretbox($payload, $nonce, $this->encryptionKey());
        $encodedPayload = self::base64UrlEncode($sealedPayload);

        return [
            'state' => $encodedPayload . '.' . hash_hmac('sha256', $encodedPayload, $this->key()),
            'codeVerifier' => $codeVerifier,
        ];
    }

    public function verify(string $state): bool
    {
        return $this->parseVerifiedState($state) !== null;
    }

    /**
     * Verify a state value and return its embedded PKCE code
     * verifier, or null when invalid or minted without one.
     */
    public function verifyAndExtractVerifier(string $state): ?string
    {
        $parsed = $this->parseVerifiedState($state);

        return $parsed['verifier'] ?? null;
    }

    /**
     * @return null|array{token: string, expiry: int, verifier: ?string}
     */
    private function parseVerifiedState(string $state): ?array
    {
        if ($state === '') {
            return null;
        }

        $separatorPosition = strrpos($state, '.');
        if ($separatorPosition === false || $separatorPosition === 0
            || $separatorPosition === strlen($state) - 1) {
            return null;
        }

        $encodedPayload = substr($state, 0, $separatorPosition);
        $providedMac = substr($state, $separatorPosition + 1);
        $expectedMac = hash_hmac('sha256', $encodedPayload, $this->key());
        if (!hash_equals($expectedMac, $providedMac)) {
            return null;
        }

        $sealedPayload = self::base64UrlDecode($encodedPayload);
        if ($sealedPayload === null || strlen($sealedPayload) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }

        $nonce = substr($sealedPayload, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $ciphertext = substr($sealedPayload, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $payload = sodium_crypto_secretbox_open($ciphertext, $nonce, $this->encryptionKey());
        if ($payload === false) {
            return null;
        }

        $parts = explode(':', $payload);
        if (count($parts) !== 2 && count($parts) !== 3) {
            return null;
        }

        [$token, $expiry] = $parts;
        $verifier = $parts[2] ?? null;
        if (preg_match('/\A[0-9a-f]{64}\z/', $token) !== 1
            || preg_match('/\A\d+\z/', $expiry) !== 1
            || ($verifier !== null && preg_match('/\A[A-Za-z0-9_-]{43}\z/', $verifier) !== 1)) {
            return null;
        }

        $expiryInt = (int) $expiry;
        if ($expiryInt <= $this->now()->getTimestamp()) {
            return null;
        }

        return ['token' => $token, 'expiry' => $expiryInt, 'verifier' => $verifier];
    }

    private function key(): string
    {
        $key = ($this->keyProvider)();
        if (trim($key) === '') {
            throw new LogicException('OAuth state key must be configured.');
        }

        return $key;
    }

    private function encryptionKey(): string
    {
        if (!function_exists('sodium_crypto_secretbox')) {
            throw new LogicException('OAuth state encryption requires the sodium extension.');
        }

        return hash_hmac('sha256', self::ENCRYPTION_KEY_CONTEXT, $this->key(), true);
    }

    private function now(): DateTimeImmutable
    {
        return ($this->clock)();
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): ?string
    {
        if ($value === '' || preg_match('/\A[A-Za-z0-9_-]+\z/', $value) !== 1) {
            return null;
        }

        $base64 = strtr($value, '-_', '+/');
        $remainder = strlen($base64) % 4;
        if ($remainder === 1) {
            return null;
        }

        if ($remainder > 0) {
            $base64 .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode($base64, true);

        return $decoded === false ? null : $decoded;
    }
}
