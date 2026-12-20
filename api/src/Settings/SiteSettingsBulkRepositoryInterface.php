<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Settings;

/**
 * Optional bulk-write capability for a site settings repository.
 *
 * SiteSettingsService checks for this interface at runtime, so a
 * repository that only implements SiteSettingsRepositoryInterface
 * keeps working through per-key put() calls. A repository that
 * implements it can save a whole admin form in one statement.
 */
interface SiteSettingsBulkRepositoryInterface extends SiteSettingsRepositoryInterface
{
    /**
     * Insert or update every record in one statement, inside a
     * transaction: either every record is stored or none is.
     *
     * Records carry the raw stored form (valueText is plain text
     * for a plain setting, ciphertext for a secret), exactly as
     * put() receives it.
     *
     * @param list<SiteSettingRecord> $records
     */
    public function saveAll(array $records): void;
}
