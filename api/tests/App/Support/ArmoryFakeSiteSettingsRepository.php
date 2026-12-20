<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App\Support;

use App\App\Http\ArmorySearchHandler;
use App\App\Http\AuthPageRenderer;
use App\App\Http\CharacterDetailHandler;
use App\App\Http\GuildViewerHandler;
use App\App\Http\HttpSupport;
use App\App\Http\ProfileSessionResolver;
use App\Auth\TokenService;
use App\Auth\TurnstileVerificationResult;
use App\Auth\TurnstileVerifierInterface;
use App\Characters\BotExclusionRepositoryInterface;
use App\Characters\BotExclusionService;
use App\Characters\CharacterRecord;
use App\Characters\CharacterRepositoryInterface;
use App\Session\CreatedSession;
use App\Settings\SettingsEncryption;
use App\Settings\SiteSettingRecord;
use App\Settings\SiteSettingsRepositoryInterface;
use App\Settings\SiteSettingsService;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Tests\Auth\InMemorySessionRepository;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;

/**
 * In-memory site settings for armory visibility tests.
 */
final class ArmoryFakeSiteSettingsRepository implements SiteSettingsRepositoryInterface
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
        $records = array_values($this->records);
        usort($records, static fn (SiteSettingRecord $left, SiteSettingRecord $right): int => $left->key <=> $right->key);

        return $records;
    }

}
