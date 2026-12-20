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
use App\Settings\BrandingAssets;
use App\Settings\SettingsEncryption;
use App\Settings\SiteSettingRecord;
use App\Settings\SiteSettingsBulkRepositoryInterface;
use App\Settings\SiteSettingsRepositoryInterface;
use App\Settings\SiteSettingsService;
use App\Tests\App\Support\FakeAccountRepository;
use App\Tests\App\Support\FakeMailer;
use App\Tests\Auth\InMemorySessionRepository;
use DateTimeImmutable;
use App\Tests\Support\TemplatesDirectory;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;
use Slim\App as SlimApplication;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\UploadedFile;
use Slim\Views\Twig;
use Slim\Views\TwigMiddleware;

require_once __DIR__ . '/HandlerFakes.php';

abstract class AdminSettingsHandlerTestCase extends TestCase
{
    protected DateTimeImmutable $now;

    protected InMemorySessionRepository $sessionRepository;

    protected SessionService $sessionService;

    protected CsrfService $csrfService;

    protected AdminSettingsFakeAdminRepository $admins;

    protected AdminSettingsFakeSettingsRepository $settingsRepository;

    protected SiteSettingsService $settings;

    protected FakeMailer $mailer;

    protected FakeAccountRepository $accounts;

    protected ?string $storedEmail = 'admin@example.com';

    protected BrandingAssets $branding;

    protected string $brandingDirectory;

    /**
     * @var list<string>
     */
    private array $uploadedPaths = [];

    /**
     * @var SlimApplication<ContainerInterface|null>
     */
    protected SlimApplication $app;

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-12-16T12:00:00+00:00');
        $clock = fn (): DateTimeImmutable => $this->now;

        $this->sessionRepository = new InMemorySessionRepository();
        $this->sessionService = new SessionService(
            $this->sessionRepository,
            $clock,
            new TokenService($clock),
        );
        $this->csrfService = new CsrfService(static fn (): string => 'test-app-key');
        $http = new HttpSupport(
            $this->csrfService,
            $this->sessionService,
            new FailClosedTurnstileVerifier(),
        );
        $resolver = new ProfileSessionResolver($this->sessionService, $http);

        $this->admins = new AdminSettingsFakeAdminRepository([42]);
        $this->settingsRepository = new AdminSettingsFakeSettingsRepository();
        $this->settings = new SiteSettingsService(
            $this->settingsRepository,
            new SettingsEncryption(static fn (): string => 'admin-settings-test-key-0123456789abcdef'),
        );

        $this->mailer = new FakeMailer();
        $this->accounts = new FakeAccountRepository();
        $this->accounts->addAccount(42, 'AdminUser', 'Password123');
        $this->brandingDirectory = sys_get_temp_dir() . '/nadeshiko-branding-' . bin2hex(random_bytes(8));
        $this->branding = new BrandingAssets($this->brandingDirectory);

        $pages = new AuthPageRenderer($this->csrfService);
        $handler = new AdminSettingsHandler(
            $resolver,
            $this->admins,
            $this->settings,
            $http,
            $pages,
            $this->mailer,
            $this->accounts,
            fn (string $canonical): ?string => $canonical === 'ADMINUSER' ? $this->storedEmail : null,
            $this->branding,
        );

        $this->app = AppFactory::create(new ResponseFactory());
        $twig = Twig::create($this->templatesPath(), [
            'cache' => false,
            'autoescape' => 'html',
        ]);
        $this->app->add(TwigMiddleware::create($this->app, $twig));
        $this->app->get(
            '/admin/settings',
            static fn (ServerRequestInterface $request, ResponseInterface $response): ResponseInterface => $handler->show($request, $response),
        );
        $this->app->post(
            '/admin/settings',
            static fn (ServerRequestInterface $request, ResponseInterface $response): ResponseInterface => $handler->save($request, $response),
        );
        $this->app->post(
            '/admin/settings/test-mail',
            static fn (ServerRequestInterface $request, ResponseInterface $response): ResponseInterface => $handler->sendTestMail($request, $response),
        );
        $this->app->get(
            '/branding/{kind}',
            static fn (ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface => $handler->brandingAsset($request, $response, $args),
        );
        $this->app->addRoutingMiddleware();
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->brandingDirectory);
        foreach ($this->uploadedPaths as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    /**
     * @param array<string, string> $cookies
     */
    protected function get(string $path, array $cookies = []): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', $path, [
            'REMOTE_ADDR' => '127.0.0.1',
        ])->withCookieParams($cookies);

        return $this->app->handle($request);
    }

    /**
     * @param array<string, string> $cookies
     * @param array<string, mixed> $body
     * @param array<string, UploadedFileInterface> $files
     */
    protected function post(string $path, array $cookies, array $body, array $files = []): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', $path, [
            'REMOTE_ADDR' => '127.0.0.1',
        ])
            ->withCookieParams($cookies)
            ->withParsedBody($body);

        if ($files !== []) {
            $request = $request->withUploadedFiles($files);
        }

        return $this->app->handle($request);
    }

    /**
     * A non-SAPI uploaded file backed by a real temporary file, so
     * moveTo() can store it exactly as a real upload would.
     */
    protected function uploadedFile(
        string $filename,
        string $contents,
        ?string $clientMediaType = null,
    ): UploadedFile {
        $path = tempnam(sys_get_temp_dir(), 'branding-upload-');
        if ($path === false) {
            throw new RuntimeException('A temporary upload file could not be created.');
        }

        file_put_contents($path, $contents);
        $this->uploadedPaths[] = $path;

        return new UploadedFile($path, $filename, $clientMediaType, strlen($contents));
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $entries = scandir($directory);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path)) {
                $this->removeDirectory($path);
                continue;
            }

            if (is_file($path)) {
                unlink($path);
            }
        }

        rmdir($directory);
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    protected function validBody(string $csrfToken, array $overrides = []): array
    {
        return array_merge([
            '_csrf' => $csrfToken,
            'registration_enabled' => '1',
            'home_changelog_display' => 'full',
            'mail_transport' => 'smtp',
            'mail_smtp_host' => 'smtp.example.test',
            'mail_smtp_port' => '2525',
            'mail_smtp_encryption' => 'tls',
            'mail_smtp_username' => 'mail-user',
            'mail_smtp_password' => '',
            'mail_from_address' => 'no-reply@example.test',
            'mail_from_name' => 'Nadeshiko Mail',
            'turnstile_site_key' => 'site-key',
            'turnstile_secret_key' => '',
            'session_idle_seconds' => '14400',
            'session_absolute_seconds' => '604800',
            'retention_security_event_days' => '180',
            'realm_display_name' => 'Test Realm',
            'realm_realmlist_host' => 'realm.example.test',
            'realm_probe_auth_port' => '3724',
            'realm_probe_world_port' => '8085',
            'realm_status_cache_seconds' => '60',
            'oauth_google_client_id' => 'google-client-id',
            'oauth_google_client_secret' => '',
        ], $overrides);
    }

    /**
     * @return array<string, string>
     */
    protected function sessionCookies(CreatedSession $created): array
    {
        return [
            SessionService::COOKIE_NAME => $created->rawToken,
            CsrfService::SESSION_CSRF_COOKIE_NAME => $created->rawCsrfToken,
        ];
    }

    protected function templatesPath(): string
    {
        return TemplatesDirectory::path();
    }
}
