<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App\Support;

use App\App\Http\AdminSettingsHandler;
use App\App\Http\AuthPageRenderer;
use App\App\Http\FailClosedTurnstileVerifier;
use App\App\Http\HttpSupport;
use App\App\Http\ProfileSessionResolver;
use App\Auth\AdminAccountRepositoryInterface;
use App\Auth\TokenService;
use App\Session\CreatedSession;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Settings\SettingsEncryption;
use App\Settings\SiteSettingRecord;
use App\Settings\SiteSettingsBulkRepositoryInterface;
use App\Settings\SiteSettingsRepositoryInterface;
use App\Settings\SiteSettingsService;
use App\Tests\App\Support\FakeAccountRepository;
use App\Tests\App\Support\FakeMailer;
use App\Tests\Auth\InMemorySessionRepository;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Slim\App as SlimApplication;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use Slim\Views\TwigMiddleware;

/**
 * In-memory site settings store for AdminSettingsHandlerTest.
 */
final class AdminSettingsFakeSettingsRepository implements SiteSettingsBulkRepositoryInterface
{
    /**
     * @var array<string, SiteSettingRecord>
     */
    private array $records = [];

    public int $putCalls = 0;

    public int $saveAllCalls = 0;

    public int $listAllCalls = 0;

    public bool $failSaveAll = false;

    /**
     * @var list<SiteSettingRecord>
     */
    public array $lastSavedRecords = [];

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
        $this->lastSavedRecords = $records;

        // Stage first so a failure stores nothing, like the
        // transaction in PdoSiteSettingsRepository.
        $staged = $this->records;
        foreach ($records as $record) {
            $staged[$record->key] = $record;
        }

        if ($this->failSaveAll) {
            throw new RuntimeException('Bulk settings save failed.');
        }

        $this->records = $staged;
    }

    public function delete(string $key): void
    {
        unset($this->records[$key]);
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        $keys = array_keys($this->records);
        sort($keys);

        return $keys;
    }

    public function listAll(): array
    {
        $this->listAllCalls++;
        $records = array_values($this->records);
        usort($records, static fn (SiteSettingRecord $left, SiteSettingRecord $right): int => $left->key <=> $right->key);

        return $records;
    }

}
