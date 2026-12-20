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

final class AdminSettingsTestMailHandlerTest extends AdminSettingsHandlerTestCase
{
    public function testTestMailUnauthenticatedGets401(): void
    {
        $response = $this->post('/admin/settings/test-mail', [], ['_csrf' => 'whatever']);

        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('"error":"authentication_required"', (string) $response->getBody());
        self::assertSame([], $this->mailer->sent);
    }

    public function testTestMailSendsOnlyToTheStoredAddress(): void
    {
        $created = $this->sessionService->create(42, 'password');

        $response = $this->post('/admin/settings/test-mail', $this->sessionCookies($created), ['_csrf' => $created->rawCsrfToken]);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"status":"ok"', (string) $response->getBody());
        self::assertCount(1, $this->mailer->sent);
        self::assertSame('admin@example.com', $this->mailer->sent[0]->to);
        self::assertSame('Test email from your CMS', $this->mailer->sent[0]->subject);
    }

    public function testTestMailWithoutStoredEmailAnswers409AndSendsNothing(): void
    {
        $this->storedEmail = null;
        $created = $this->sessionService->create(42, 'password');

        $response = $this->post('/admin/settings/test-mail', $this->sessionCookies($created), ['_csrf' => $created->rawCsrfToken]);

        self::assertSame(409, $response->getStatusCode());
        self::assertStringContainsString('"error":"email_unavailable"', (string) $response->getBody());
        self::assertSame([], $this->mailer->sent);
    }

    public function testTestMailDeliveryFailureAnswers502(): void
    {
        $this->mailer->throwsOnSend = true;
        $created = $this->sessionService->create(42, 'password');

        $response = $this->post('/admin/settings/test-mail', $this->sessionCookies($created), ['_csrf' => $created->rawCsrfToken]);

        self::assertSame(502, $response->getStatusCode());
        self::assertStringContainsString('"error":"mail_failed"', (string) $response->getBody());
    }
}
