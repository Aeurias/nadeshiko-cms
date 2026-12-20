<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Settings;

use App\Settings\SettingsEncryption;
use App\Settings\SiteSettingRecord;
use App\Settings\SiteSettingsBulkRepositoryInterface;
use App\Settings\SiteSettingsRepositoryInterface;
use App\Settings\SiteSettingsService;
use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * In-memory fake repository for SiteSettingsServiceTest.
 *
 * Stores SiteSettingRecord values by key, exactly as a real
 * repository reads them back, so a test can inspect the raw
 * stored form a service write produced.
 */
final class InMemorySiteSettingsRepository implements SiteSettingsBulkRepositoryInterface
{
    /**
     * @var array<string, SiteSettingRecord>
     */
    private array $records = [];

    public int $putCalls = 0;

    public int $saveAllCalls = 0;

    public bool $failNextSaveAll = false;

    public function get(string $key): ?SiteSettingRecord
    {
        return $this->records[$key] ?? null;
    }

    public function put(string $key, string $valueText, bool $isSecret, DateTimeImmutable $now): void
    {
        $this->putCalls++;
        $this->records[$key] = new SiteSettingRecord($key, $isSecret, $valueText, $now);
    }

    /**
     * @param list<SiteSettingRecord> $records
     */
    public function saveAll(array $records): void
    {
        $this->saveAllCalls++;

        // Stage first so a failure stores nothing, like the
        // transaction in PdoSiteSettingsRepository.
        $staged = $this->records;
        foreach ($records as $record) {
            $staged[$record->key] = $record;
        }

        if ($this->failNextSaveAll) {
            $this->failNextSaveAll = false;
            throw new RuntimeException('Bulk save failed.');
        }

        $this->records = $staged;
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

    public int $listAllCalls = 0;

    public function listAll(): array
    {
        $this->listAllCalls++;
        if ($this->failOnce) {
            $this->failOnce = false;
            throw new \RuntimeException('Repository unavailable.');
        }
        $records = array_values($this->records);
        usort($records, static fn (SiteSettingRecord $left, SiteSettingRecord $right): int => $left->key <=> $right->key);

        return $records;
    }

    public function failNextListAll(): void
    {
        $this->failOnce = true;
    }

    private bool $failOnce = false;
}

/**
 * Fake repository without bulk support, to prove the service
 * falls back to one put() per entry.
 */
final class PerKeySiteSettingsRepository implements SiteSettingsRepositoryInterface
{
    /**
     * @var array<string, SiteSettingRecord>
     */
    public array $records = [];

    public int $putCalls = 0;

    public function get(string $key): ?SiteSettingRecord
    {
        return $this->records[$key] ?? null;
    }

    public function put(string $key, string $valueText, bool $isSecret, DateTimeImmutable $now): void
    {
        $this->putCalls++;
        $this->records[$key] = new SiteSettingRecord($key, $isSecret, $valueText, $now);
    }

    public function delete(string $key): void
    {
        unset($this->records[$key]);
    }

    public function keys(): array
    {
        return array_keys($this->records);
    }

    public function listAll(): array
    {
        return array_values($this->records);
    }
}

abstract class SiteSettingsServiceTestCase extends TestCase
{
    protected InMemorySiteSettingsRepository $repository;

    protected SiteSettingsService $service;

    protected function setUp(): void
    {
        $this->repository = new InMemorySiteSettingsRepository();
        $this->service = new SiteSettingsService(
            $this->repository,
            new SettingsEncryption(static fn (): string => 'service-test-key-0123456789abcdef'),
        );
    }

    /**
     * @return list<string>
     */
    protected static function invalidKeys(): array
    {
        return [
            '',
            'a',
            'Upper.key',
            '1starts-with-digit',
            '-starts-with-hyphen',
            'has space',
            'has/slash',
            str_repeat('a', 65),
        ];
    }

    /**
     * @param Closure(): mixed $call
     */
    protected static function assertInvalidKeyThrows(Closure $call, string $message): void
    {
        try {
            $call();
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Invalid setting key.', $exception->getMessage(), $message);

            return;
        }

        self::fail($message);
    }

}
