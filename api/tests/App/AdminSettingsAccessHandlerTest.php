<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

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
use App\Tests\App\Support\AdminSettingsHandlerTestCase;
use App\Tests\App\Support\AdminSettingsFakeAdminRepository;
use App\Tests\App\Support\AdminSettingsFakeSettingsRepository;

final class AdminSettingsAccessHandlerTest extends AdminSettingsHandlerTestCase
{
    public function testUnauthenticatedRequestsGet401(): void
    {
        $show = $this->get('/admin/settings');
        self::assertSame(401, $show->getStatusCode());
        self::assertStringContainsString('"error":"authentication_required"', (string) $show->getBody());

        $save = $this->post('/admin/settings', [], $this->validBody('ignored-csrf'));
        self::assertSame(401, $save->getStatusCode());
        self::assertStringContainsString('"error":"authentication_required"', (string) $save->getBody());
        self::assertNull($this->settings->getPlain('realm.display_name'));
    }

    public function testNonAdminRequestsGet403ForBothMethods(): void
    {
        $created = $this->sessionService->create(7, 'password');
        $cookies = $this->sessionCookies($created);

        $show = $this->get('/admin/settings', $cookies);
        self::assertSame(403, $show->getStatusCode());
        self::assertStringContainsString('"error":"admin_required"', (string) $show->getBody());

        $save = $this->post('/admin/settings', $cookies, $this->validBody($created->rawCsrfToken));
        self::assertSame(403, $save->getStatusCode());
        self::assertStringContainsString('"error":"admin_required"', (string) $save->getBody());
        self::assertNull($this->settings->getPlain('realm.display_name'));
    }
}
