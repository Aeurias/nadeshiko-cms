<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\Settings\SiteSettingRecord;
use App\Settings\SiteSettingsRepositoryInterface;
use DateTimeImmutable;

/**
 * In-memory site settings for player tool handler tests.
 * Stores rows exactly as a real repository reads them back.
 */
final class PlayerToolsFakeSettingsRepository implements SiteSettingsRepositoryInterface
{
    /**
     * @var array<string, SiteSettingRecord>
     */
    private array $records = [];

    public function get(string $key): ?SiteSettingRecord
    {
        return $this->records[$key] ?? null;
    }

    public function put(string $key, string $valueText, bool $isSecret, DateTimeImmutable $now): void
    {
        $this->records[$key] = new SiteSettingRecord($key, $isSecret, $valueText, $now);
    }

    public function delete(string $key): void
    {
        unset($this->records[$key]);
    }

    public function keys(): array
    {
        $keys = array_keys($this->records);
        sort($keys);

        return $keys;
    }

    public function listAll(): array
    {
        $records = array_values($this->records);
        usort($records, static fn (SiteSettingRecord $left, SiteSettingRecord $right): int => $left->key <=> $right->key);

        return $records;
    }
}
