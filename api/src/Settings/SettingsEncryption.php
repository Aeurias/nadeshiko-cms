<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Settings;

use Closure;
use LogicException;
use RuntimeException;

/**
 * AES-256-GCM encryption for secret site settings.
 *
 * The key provider supplies the configured secret (in the
 * index wiring this will be APP_KEY). The encryption key is
 * the raw SHA-256 hash of the trimmed configured value, so
 * any configured string yields the 32 bytes AES-256 needs.
 * Rotating the configured value makes every stored secret
 * unreadable: re-enter each secret after a rotation.
 *
 * Stored form is 'enc:v1:' followed by base64 of
 * iv (12 random bytes) || tag (16 bytes) || ciphertext.
 * A fresh random IV per call means encrypting the same
 * plain text twice gives different stored values.
 */
final class SettingsEncryption
{
    private const PREFIX = 'enc:v1:';
    private const IV_BYTES = 12;
    private const TAG_BYTES = 16;

    /**
     * @param Closure(): string $keyProvider
     */
    public function __construct(
        private readonly Closure $keyProvider,
    ) {
    }

    public function encrypt(string $plain, string $aad = ''): string
    {
        $iv = random_bytes(self::IV_BYTES);
        $tag = '';
        $cipher = openssl_encrypt(
            $plain,
            'aes-256-gcm',
            $this->key(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $aad,
        );

        if ($cipher === false) {
            throw new RuntimeException('Setting could not be encrypted.');
        }

        return self::PREFIX . base64_encode($iv . $tag . $cipher);
    }

    public function decrypt(string $stored, string $aad = ''): string
    {
        if (!$this->isEncrypted($stored)) {
            throw new SettingsDecryptionException('Stored setting could not be decrypted.');
        }

        $payload = base64_decode(substr($stored, strlen(self::PREFIX)), true);
        if ($payload === false || strlen($payload) < self::IV_BYTES + self::TAG_BYTES) {
            throw new SettingsDecryptionException('Stored setting could not be decrypted.');
        }

        $iv = substr($payload, 0, self::IV_BYTES);
        $tag = substr($payload, self::IV_BYTES, self::TAG_BYTES);
        $cipher = substr($payload, self::IV_BYTES + self::TAG_BYTES);

        $plain = openssl_decrypt(
            $cipher,
            'aes-256-gcm',
            $this->key(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $aad,
        );
        if ($plain === false) {
            throw new SettingsDecryptionException('Stored setting could not be decrypted.');
        }

        return $plain;
    }

    public function isEncrypted(string $stored): bool
    {
        return str_starts_with($stored, self::PREFIX);
    }

    private function key(): string
    {
        $configured = trim(($this->keyProvider)());
        if (strlen($configured) < 32) {
            throw new LogicException('Settings encryption key must be configured.');
        }

        return hash('sha256', $configured, true);
    }
}
