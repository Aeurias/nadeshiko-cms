<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Settings;

use DateTimeImmutable;

/**
 * Persistence for the site_settings table in wow_cms.
 *
 * Implementations store and return the raw stored form only:
 * valueText is plain text for a plain setting, or the
 * SettingsEncryption ciphertext for a secret. Encryption and
 * decryption live in SiteSettingsService, never here, so a
 * repository can be read or replaced without the APP_KEY.
 */
interface SiteSettingsRepositoryInterface
{
    /**
     * Find one setting by key, or null when no row matches.
     */
    public function get(string $key): ?SiteSettingRecord;

    /**
     * Insert the setting, or update it when the key already
     * exists (upsert on the primary key).
     */
    public function put(string $key, string $valueText, bool $isSecret, DateTimeImmutable $now): void;

    /**
     * Delete one setting. Deleting an absent key is a no-op.
     */
    public function delete(string $key): void;

    /**
     * Every stored setting key, in ascending order.
     *
     * @return list<string>
     */
    public function keys(): array;

    /**
     * Every stored setting row, in key order. The service uses
     * this for its per-request load-all cache, so one request
     * costs one query however many keys it reads.
     *
     * @return list<SiteSettingRecord>
     */
    public function listAll(): array;
}
