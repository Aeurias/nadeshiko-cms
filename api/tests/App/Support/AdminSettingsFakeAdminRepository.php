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
 * In-memory admin account store for AdminSettingsHandlerTest.
 */
final class AdminSettingsFakeAdminRepository implements AdminAccountRepositoryInterface
{
    /**
     * @var list<int>
     */
    private array $adminIds;

    /**
     * @param list<int> $adminIds
     */
    public function __construct(array $adminIds)
    {
        $this->adminIds = $adminIds;
    }

    public function isAdmin(int $accountId): bool
    {
        return in_array($accountId, $this->adminIds, true);
    }

    public function grant(int $accountId, ?string $grantedBy, DateTimeImmutable $now): void
    {
        if (!in_array($accountId, $this->adminIds, true)) {
            $this->adminIds[] = $accountId;
        }
    }

    public function revoke(int $accountId): void
    {
        $this->adminIds = array_values(array_filter(
            $this->adminIds,
            static fn (int $id): bool => $id !== $accountId,
        ));
    }

    /**
     * @return list<int>
     */
    public function listAdminIds(): array
    {
        return $this->adminIds;
    }
}
