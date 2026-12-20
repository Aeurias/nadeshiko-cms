<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Settings;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * One stored site setting row, exactly as the repository keeps it.
 *
 * key must match /^[a-z][a-z0-9_.-]{1,63}$/: a lowercase letter,
 * then 1 to 63 lowercase letters, digits, underscores, dots or
 * hyphens, so a key is at most 64 characters and always fits the
 * VARCHAR(64) column. valueText is the raw stored form — plain
 * text for a plain setting, or SettingsEncryption ciphertext
 * ('enc:v1:...') for a secret — and is never decrypted here.
 * Callers that need the usable value go through
 * SiteSettingsService.
 */
final readonly class SiteSettingRecord
{
    public function __construct(
        public string $key,
        public bool $isSecret,
        public string $valueText,
        public DateTimeImmutable $updatedAt,
    ) {
        if (preg_match('/\A[a-z][a-z0-9_.-]{1,63}\z/', $this->key) !== 1) {
            throw new InvalidArgumentException('Invalid setting key.');
        }
    }
}
