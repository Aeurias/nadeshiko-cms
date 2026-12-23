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

final class AdminSettingsSaveHandlerTest extends AdminSettingsHandlerTestCase
{
    public function testSaveUpdatesPlainAndSecretSettings(): void
    {
        $this->settings->setPlain('realm.display_name', 'Old Realm');
        $this->settings->setSecret('mail.smtp_password', 'old-smtp-password');

        $created = $this->sessionService->create(42, 'password');
        $body = $this->validBody($created->rawCsrfToken, [
            'mail_smtp_host' => 'smtp.new.test',
            'mail_smtp_port' => '587',
            'mail_smtp_password' => 'new-smtp-password',
            'turnstile_secret_key' => 'new-turnstile-secret',
            'oauth_google_client_secret' => 'new-google-secret',
            'oauth_google_client_id' => 'new-google-client-id',
            'realm_display_name' => 'New Realm',
            'oauth_google_enabled' => '1',
            'tool_rename_enabled' => '1',
            'session_idle_seconds' => '7200',
        ]);
        unset($body['registration_enabled']);

        $response = $this->post('/admin/settings', $this->sessionCookies($created), $body);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/admin/settings', substr($response->getHeaderLine('Location'), 0, 15));
        self::assertSame('0', $this->settings->getPlain('registration_enabled'));
        self::assertSame('smtp', $this->settings->getPlain('mail.transport'));
        self::assertSame('smtp.new.test', $this->settings->getPlain('mail.smtp_host'));
        self::assertSame('587', $this->settings->getPlain('mail.smtp_port'));
        self::assertSame('New Realm', $this->settings->getPlain('realm.display_name'));
        self::assertSame('7200', $this->settings->getPlain('session.idle_seconds'));
        self::assertSame('1', $this->settings->getPlain('oauth.google.enabled'));
        self::assertSame('new-google-client-id', $this->settings->getPlain('oauth.google.client_id'));
        self::assertSame('1', $this->settings->getPlain('tool.rename.enabled'));
        self::assertSame('new-smtp-password', $this->settings->getSecret('mail.smtp_password'));
        self::assertSame('new-turnstile-secret', $this->settings->getSecret('turnstile.secret_key'));
        self::assertSame('new-google-secret', $this->settings->getSecret('oauth.google.client_secret'));
    }

    public function testSaveWritesThePageVisibilitySettings(): void
    {
        $this->settings->setPlain('armory.guild_visibility', 'allowlist');

        $created = $this->sessionService->create(42, 'password');
        $body = $this->validBody($created->rawCsrfToken, [
            'armory_requires_login' => '1',
            'guild_requires_login' => '1',
        ]);

        $response = $this->post('/admin/settings', $this->sessionCookies($created), $body);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('signed_in', $this->settings->getPlain('armory.visibility'));
        self::assertSame('allowlist', $this->settings->getPlain('armory.guild_visibility'), 'an existing allowlist survives the switch');
        self::assertSame('public', $this->settings->getPlain('map.visibility'), 'an unchecked switch makes the page public');
    }

    public function testSaveWithBlankSecretsKeepsExistingSecrets(): void
    {
        $this->settings->setSecret('mail.smtp_password', 'keep-smtp-password');
        $this->settings->setSecret('turnstile.secret_key', 'keep-turnstile-secret');
        $this->settings->setSecret('oauth.google.client_secret', 'keep-google-secret');
        $this->settings->setSecret('oauth.gitlab.client_secret', 'keep-gitlab-secret');
        $this->settings->setPlain('realm.display_name', 'Before Realm');

        $created = $this->sessionService->create(42, 'password');
        $body = $this->validBody($created->rawCsrfToken, [
            'mail_smtp_password' => '',
            'turnstile_secret_key' => '',
            'oauth_google_client_secret' => '',
            'oauth_gitlab_client_secret' => '',
            'realm_display_name' => 'After Realm',
        ]);

        $response = $this->post('/admin/settings', $this->sessionCookies($created), $body);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/admin/settings', substr($response->getHeaderLine('Location'), 0, 15));
        self::assertSame('After Realm', $this->settings->getPlain('realm.display_name'));
        self::assertSame('keep-smtp-password', $this->settings->getSecret('mail.smtp_password'));
        self::assertSame('keep-turnstile-secret', $this->settings->getSecret('turnstile.secret_key'));
        self::assertSame('keep-google-secret', $this->settings->getSecret('oauth.google.client_secret'));
        self::assertSame('keep-gitlab-secret', $this->settings->getSecret('oauth.gitlab.client_secret'));
    }

    public function testSaveWritesTheWholeFormInOneBulkCall(): void
    {
        $created = $this->sessionService->create(42, 'password');

        $response = $this->post(
            '/admin/settings',
            $this->sessionCookies($created),
            $this->validBody($created->rawCsrfToken),
        );

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/admin/settings', substr($response->getHeaderLine('Location'), 0, 15));
        self::assertSame(1, $this->settingsRepository->saveAllCalls);
        self::assertSame(0, $this->settingsRepository->putCalls);

        $keys = array_map(
            static fn (SiteSettingRecord $record): string => $record->key,
            $this->settingsRepository->lastSavedRecords,
        );
        self::assertGreaterThan(40, count($keys));
        self::assertSame($keys, array_values(array_unique($keys)));
        self::assertContains('mail.smtp_host', $keys);
        self::assertContains('realm.display_name', $keys);
        self::assertContains('tool.deletedrestore.cooldown_seconds', $keys);
    }

    public function testSaveFailureLeavesEverySettingUnchanged(): void
    {
        $this->settings->setPlain('realm.display_name', 'Original Realm');
        $this->settings->setSecret('mail.smtp_password', 'original-password');
        self::assertSame('Original Realm', $this->settings->getPlain('realm.display_name'));
        self::assertSame('original-password', $this->settings->getSecret('mail.smtp_password'));
        $listAllCalls = $this->settingsRepository->listAllCalls;
        $putCalls = $this->settingsRepository->putCalls;
        $this->settingsRepository->failSaveAll = true;

        $created = $this->sessionService->create(42, 'password');
        $body = $this->validBody($created->rawCsrfToken, [
            'realm_display_name' => 'Changed Realm',
            'mail_smtp_password' => 'changed-password',
        ]);

        try {
            $this->post('/admin/settings', $this->sessionCookies($created), $body);
            self::fail('A failed bulk save must throw.');
        } catch (RuntimeException $exception) {
            self::assertSame('Bulk settings save failed.', $exception->getMessage());
        }

        self::assertSame(1, $this->settingsRepository->saveAllCalls);
        self::assertSame($putCalls, $this->settingsRepository->putCalls);
        self::assertSame('Original Realm', $this->settings->getPlain('realm.display_name'));
        self::assertSame('original-password', $this->settings->getSecret('mail.smtp_password'));
        self::assertSame($listAllCalls, $this->settingsRepository->listAllCalls);
    }

    public function testSaveStoresAuthentikIssuerWithoutTrailingSlash(): void
    {
        $created = $this->sessionService->create(42, 'password');
        $body = $this->validBody($created->rawCsrfToken, [
            'oauth_authentik_issuer_url' => 'https://authentik.example.test/application/o/nadeshiko/',
        ]);

        $response = $this->post('/admin/settings', $this->sessionCookies($created), $body);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/admin/settings', substr($response->getHeaderLine('Location'), 0, 15));
        self::assertSame('https://authentik.example.test/application/o/nadeshiko', $this->settings->getPlain('oauth.authentik.issuer_url'));
    }

    public function testSaveWithNonHttpsAuthentikIssuerReturns400AndWritesNothing(): void
    {
        $this->settings->setPlain('realm.display_name', 'Original Realm');
        $this->settings->setPlain('oauth.authentik.issuer_url', 'https://stored.example.test');

        $created = $this->sessionService->create(42, 'password');
        $body = $this->validBody($created->rawCsrfToken, [
            'realm_display_name' => 'Changed Realm Should Not Save',
            'oauth_authentik_issuer_url' => 'http://authentik.example.test',
        ]);

        $response = $this->post('/admin/settings', $this->sessionCookies($created), $body);

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"invalid_settings"', (string) $response->getBody());
        self::assertSame('Original Realm', $this->settings->getPlain('realm.display_name'));
        self::assertSame('https://stored.example.test', $this->settings->getPlain('oauth.authentik.issuer_url'));
    }

    public function testSaveWithInvalidPortReturns400AndWritesNothing(): void
    {
        $this->settings->setPlain('realm.display_name', 'Original Realm');
        $this->settings->setPlain('realm.probe_auth_port', '3724');

        $created = $this->sessionService->create(42, 'password');
        $body = $this->validBody($created->rawCsrfToken, [
            'realm_display_name' => 'Changed Realm Should Not Save',
            'realm_probe_auth_port' => '99999',
        ]);

        $response = $this->post('/admin/settings', $this->sessionCookies($created), $body);

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"invalid_settings"', (string) $response->getBody());
        self::assertSame('Original Realm', $this->settings->getPlain('realm.display_name'));
        self::assertSame('3724', $this->settings->getPlain('realm.probe_auth_port'));
    }

    public function testSaveWithBadCsrfReturns400AndWritesNothing(): void
    {
        $this->settings->setPlain('realm.display_name', 'Original Realm');

        $created = $this->sessionService->create(42, 'password');
        $body = $this->validBody('wrong-token', [
            'realm_display_name' => 'Changed Realm Should Not Save',
        ]);

        $response = $this->post('/admin/settings', $this->sessionCookies($created), $body);

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"csrf_failed"', (string) $response->getBody());
        self::assertSame('Original Realm', $this->settings->getPlain('realm.display_name'));
    }
}
