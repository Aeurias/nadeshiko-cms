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

final class AdminSettingsShowHandlerTest extends AdminSettingsHandlerTestCase
{
    public function testAdminShowRendersValuesAndSecretFlagsWithoutSecretValues(): void
    {
        $this->settings->setPlain('registration_enabled', '1');
        $this->settings->setPlain('mail.transport', 'smtp');
        $this->settings->setPlain('mail.smtp_host', 'smtp.internal.test');
        $this->settings->setPlain('mail.smtp_port', '2525');
        $this->settings->setPlain('mail.smtp_encryption', 'tls');
        $this->settings->setPlain('mail.smtp_username', 'mail-user');
        $this->settings->setPlain('mail.from_address', 'no-reply@example.test');
        $this->settings->setPlain('mail.from_name', 'Nadeshiko Mail');
        $this->settings->setPlain('turnstile.site_key', 'site-key-visible');
        $this->settings->setPlain('session.idle_seconds', '3600');
        $this->settings->setPlain('session.absolute_seconds', '86400');
        $this->settings->setPlain('retention.security_event_days', '90');
        $this->settings->setPlain('realm.display_name', 'Unique Realm Name');
        $this->settings->setPlain('realm.realmlist_host', 'realm.example.test');
        $this->settings->setPlain('realm.probe_auth_port', '3724');
        $this->settings->setPlain('realm.probe_world_port', '8085');
        $this->settings->setPlain('realm.status_cache_seconds', '60');
        $this->settings->setPlain('oauth.google.enabled', '1');
        $this->settings->setPlain('oauth.google.client_id', 'google-client-visible');
        $this->settings->setSecret('mail.smtp_password', 'CANARY-SMTP-PASSWORD-12345');
        $this->settings->setSecret('turnstile.secret_key', 'CANARY-TURNSTILE-SECRET-67890');
        $this->settings->setSecret('oauth.google.client_secret', 'CANARY-GOOGLE-SECRET-abcde');

        $created = $this->sessionService->create(42, 'password');
        $response = $this->get('/admin/settings', $this->sessionCookies($created));
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Site settings', $body);
        self::assertStringContainsString('smtp.internal.test', $body);
        self::assertStringContainsString('value="2525"', $body);
        self::assertStringContainsString('site-key-visible', $body);
        self::assertStringContainsString('Unique Realm Name', $body);
        self::assertStringContainsString('realm.example.test', $body);
        self::assertStringContainsString('google-client-visible', $body);
        self::assertStringContainsString('value="3600"', $body);
        self::assertStringContainsString('Configured — leave blank to keep', $body);
        self::assertStringContainsString('Leave blank to keep current value', $body);
        self::assertStringContainsString('Steam signs users in with OpenID 2.0', $body);
        self::assertStringNotContainsString('steamcommunity.com/dev/apikey', $body);
        self::assertStringContainsString('data-oauth-step-label="1"', $body);
        self::assertStringContainsString('name="_csrf" value="' . $created->rawCsrfToken . '"', $body);
        self::assertStringNotContainsString('CANARY-SMTP-PASSWORD-12345', $body);
        self::assertStringNotContainsString('CANARY-TURNSTILE-SECRET-67890', $body);
        self::assertStringNotContainsString('CANARY-GOOGLE-SECRET-abcde', $body);
        // Every field on the page comes from one listAll() load.
        self::assertSame(1, $this->settingsRepository->listAllCalls);
    }

    public function testAdminShowUsesDefaultsWhenSettingsAreAbsent(): void
    {
        $created = $this->sessionService->create(42, 'password');
        $response = $this->get('/admin/settings', $this->sessionCookies($created));
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('value="1800"', $body);
        self::assertStringContainsString('value="7200"', $body);
        self::assertStringContainsString('value="180"', $body);
        self::assertStringContainsString('value="3724"', $body);
        self::assertStringContainsString('value="8085"', $body);
        self::assertStringContainsString('value="60"', $body);
        self::assertStringContainsString('value="tls" selected', $body);
        self::assertStringNotContainsString('Configured — leave blank to keep', $body);
    }

    public function testAdminShowRendersGroupedTabsAndEveryFieldOnce(): void
    {
        $created = $this->sessionService->create(42, 'password');
        $response = $this->get('/admin/settings', $this->sessionCookies($created));
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());

        foreach (['general', 'pages', 'bots', 'design', 'captcha', 'mail', 'oauth', 'misc', 'branding', 'client-data'] as $tab) {
            self::assertStringContainsString('id="settings-tab-' . $tab . '"', $body);
            self::assertStringContainsString('id="settings-' . $tab . '"', $body);
        }

        // The tokens and appearance editors live in the Design tab,
        // before the Captcha panel.
        self::assertStringContainsString('id="settings-tokens-heading"', $body);
        self::assertStringContainsString('setup-client-data.ps1', $body);
        self::assertStringContainsString('Client data', $body);
        self::assertLessThan(
            strpos($body, 'id="settings-captcha"'),
            strpos($body, 'id="settings-tokens-heading"'),
        );
        self::assertLessThan(
            strpos($body, 'id="settings-captcha"'),
            strpos($body, 'id="settings-appearance-heading"'),
        );
        // Mail fields sit in the Mail panel, before OAuth begins.
        self::assertLessThan(
            strpos($body, 'name="mail_smtp_host"'),
            strpos($body, 'id="settings-mail"'),
        );
        self::assertLessThan(
            strpos($body, 'id="settings-oauth"'),
            strpos($body, 'name="mail_smtp_host"'),
        );

        // Every field name appears exactly once across the page, except
        // _csrf which each form carries. A radio group repeats its name
        // by design, so leave radios out.
        $withoutRadios = preg_replace('/<input[^>]*type="radio"[^>]*>/', '', $body) ?? $body;
        preg_match_all('/<(?:input|select|textarea)[^>]*name="([^"]+)"/', $withoutRadios, $matches);
        $names = array_values(array_filter(
            $matches[1],
            static fn (string $name): bool => $name !== '_csrf',
        ));
        self::assertNotEmpty($names);
        self::assertSame(array_values(array_unique($names)), $names);
        self::assertSame(1, substr_count($body, 'name="_csrf"'));

        // Each password field has a show/hide toggle aimed at its id.
        preg_match_all('/<input[^>]*type="password"[^>]*>/', $body, $passwordInputs);
        preg_match_all('/data-secret-toggle="([^"]+)"/', $body, $toggles);
        self::assertNotEmpty($passwordInputs[0]);
        self::assertCount(count($passwordInputs[0]), $toggles[1]);
        foreach ($toggles[1] as $target) {
            self::assertStringContainsString('id="' . $target . '"', $body);
        }

        // Test mail posts to its own route from the single multipart
        // settings form, which also carries the branding uploads.
        self::assertStringContainsString('formaction="/admin/settings/test-mail"', $body);
        self::assertSame(1, substr_count($body, '<form'));
        self::assertStringContainsString('action="/admin/settings" enctype="multipart/form-data"', $body);
        self::assertStringNotContainsString('/admin/settings/branding', $body);
        self::assertSame(1, substr_count($body, '>Save settings</button>'));
        self::assertStringNotContainsString('Save branding', $body);
    }
}
