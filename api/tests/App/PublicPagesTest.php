<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Http\AccessibilityPageHandler;
use App\App\Http\AuthPageRenderer;
use App\App\Http\LicencePageHandler;
use App\App\Http\PrivacyNoticeHandler;
use App\Session\CsrfService;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\App as SlimApplication;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use Slim\Views\TwigMiddleware;

final class PublicPagesTest extends TestCase
{
    private const string SOURCE_REPO_URL = 'https://github.com/Aeurias/nadeshiko-cms';

    public function testPrivacyPageRendersPublicly(): void
    {
        $response = $this->get($this->makeApp(), '/privacy');

        self::assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();
        self::assertMatchesRegularExpression('/<h1[^>]*>\s*Privacy notice/', $body);
        self::assertStringContainsString('Skip to main content', $body);
    }

    public function testLicencePageRendersWithSourceRepoUrl(): void
    {
        $response = $this->get($this->makeApp(), '/licence');

        self::assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();
        self::assertStringContainsString('Licence and source code', $body);
        self::assertStringContainsString('European Union Public', $body);
        self::assertStringContainsString('Licence (EUPL), version 1.2', $body);
        self::assertStringContainsString('NOTICE', $body);
        self::assertStringContainsString('git clone ' . self::SOURCE_REPO_URL, $body);
        self::assertStringContainsString('href="' . self::SOURCE_REPO_URL . '"', $body);
    }

    public function testRobotsTxtAllowsPublicPagesAndDisallowsPrivatePaths(): void
    {
        $path = $this->publicFilePath('robots.txt');
        self::assertFileExists($path);

        $contents = file_get_contents($path);
        self::assertIsString($contents);
        self::assertStringContainsString('User-agent: *', $contents);
        self::assertStringContainsString('Allow: /', $contents);
        self::assertStringContainsString('Disallow: /auth/', $contents);
        self::assertStringContainsString('Disallow: /profile/', $contents);
        self::assertStringContainsString('Disallow: /admin/', $contents);
        self::assertStringContainsString('Disallow: /tools/', $contents);
        self::assertStringContainsString('Disallow: /api/', $contents);
        self::assertStringNotContainsString('Sitemap:', $contents);
    }

    public function testSecurityTxtHasContactExpiresAndCommentedCanonical(): void
    {
        $path = $this->publicFilePath('.well-known/security.txt');
        self::assertFileExists($path);

        $contents = file_get_contents($path);
        self::assertIsString($contents);
        self::assertStringContainsString(
            'Contact: https://github.com/Aeurias/nadeshiko-cms/security/advisories/new',
            $contents,
        );
        self::assertStringContainsString('Expires: 2027-12-16T00:00:00Z', $contents);
        self::assertStringContainsString('# Canonical:', $contents);
    }

    /**
     * @return SlimApplication<ContainerInterface|null>
     */
    private function makeApp(): SlimApplication
    {
        $csrf = new CsrfService(static fn (): string => 'test-app-key');
        $pages = new AuthPageRenderer($csrf);

        $app = AppFactory::create(new ResponseFactory());

        $twigView = Twig::create($this->templatesPath(), [
            'cache' => false,
            'autoescape' => 'html',
        ]);
        $app->add(TwigMiddleware::create($app, $twigView));

        $privacy = new PrivacyNoticeHandler($pages);
        $licence = new LicencePageHandler($pages, self::SOURCE_REPO_URL);

        $app->get('/privacy', $privacy->show(...));
        $app->get('/licence', $licence->show(...));

        $app->addRoutingMiddleware();

        return $app;
    }

    /**
     * @param SlimApplication<ContainerInterface|null> $app
     */
    private function get(SlimApplication $app, string $path): ResponseInterface
    {
        return $app->handle((new ServerRequestFactory())->createServerRequest('GET', $path, [
            'REMOTE_ADDR' => '127.0.0.1',
        ]));
    }

    private function templatesPath(): string
    {
        $candidates = [
            dirname(__DIR__, 2) . '/templates',
            dirname(__DIR__, 3) . '/templates',
        ];

        foreach ($candidates as $candidate) {
            if (is_file($candidate . '/legal/privacy.twig')) {
                return $candidate;
            }
        }

        return $candidates[0];
    }

    private function publicFilePath(string $relativePath): string
    {
        $candidates = [
            dirname(__DIR__, 3) . '/public/' . $relativePath,
            dirname(__DIR__, 2) . '/public/' . $relativePath,
        ];

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return $candidates[0];
    }
}
