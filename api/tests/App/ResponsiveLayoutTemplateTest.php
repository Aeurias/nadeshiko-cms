<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\Tests\Support\TemplatesDirectory;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class ResponsiveLayoutTemplateTest extends TestCase
{
    public function testHeaderProvidesAMobileMenuToggle(): void
    {
        $body = $this->renderHome();

        self::assertStringContainsString(
            '<button class="cms-header__menu-button ui-button" type="button" aria-expanded="false" aria-controls="cms-header-menu" hidden>Menu</button>',
            $body
        );
        self::assertMatchesRegularExpression(
            '#<div class="cms-header__menu" id="cms-header-menu">\s*<nav class="cms-header-nav".*?</nav>\s*<div class="cms-header-actions">#s',
            $body
        );
    }

    public function testResponsiveAssetsAreLoadedAfterTheStyleSheets(): void
    {
        $body = $this->renderHome();

        self::assertStringContainsString(
            '<link rel="stylesheet" href="/assets/css/responsive.css?v=test-version" media="(max-width: 1024px)">',
            $body
        );
        self::assertStringContainsString(
            '<script src="/assets/js/responsive.js?v=test-version"></script>',
            $body
        );
        self::assertLessThan(
            strpos($body, 'href="/assets/css/responsive.css?v=test-version"'),
            strpos($body, 'href="/assets/css/fonts.css?v=test-version"')
        );
    }

    public function testPageSpecificStylesheetsLoadOnlyWhereNeeded(): void
    {
        $home = $this->renderHome();

        self::assertStringNotContainsString('/assets/css/auth.css', $home);
        self::assertStringNotContainsString('/assets/css/tables.css', $home);
        self::assertStringContainsString(
            '<link rel="stylesheet" href="/assets/css/home.css?v=test-version">',
            $home
        );

        $profile = $this->renderTemplate('profile/index.twig');

        self::assertStringContainsString(
            '<link rel="stylesheet" href="/assets/css/auth.css?v=test-version">',
            $profile
        );
        self::assertStringContainsString(
            '<link rel="stylesheet" href="/assets/css/tables.css?v=test-version">',
            $profile
        );

        $login = $this->renderTemplate('auth/login.twig');

        self::assertStringContainsString(
            '<link rel="stylesheet" href="/assets/css/auth.css?v=test-version">',
            $login
        );
        self::assertStringNotContainsString('/assets/css/tables.css', $login);
    }

    public function testHomeOmitsArtWhenNoImageIsConfigured(): void
    {
        $body = $this->renderHome();

        self::assertStringNotContainsString('/assets/img/wow/', $body);
        self::assertStringNotContainsString('rel="preload" as="image"', $body);
        self::assertStringContainsString('class="cms-home__banner"', $body);
        self::assertStringNotContainsString('cms-home__banner--art', $body);
        self::assertStringNotContainsString('crimson-pro-italic-400.woff2', $body);
        self::assertStringNotContainsString('cinzel-decorative-700.woff2', $body);
    }

    public function testHomeUsesConfiguredHeroAndInfoImages(): void
    {
        $body = $this->renderTemplate('home.twig', [
            'changelog_display' => 'hidden',
            'hero_image' => '/media/hero.webp',
            'info_image' => '/media/info.webp',
        ]);

        self::assertStringContainsString('href="/media/hero.webp" fetchpriority="high"', $body);
        self::assertStringContainsString('cms-home__banner cms-home__banner--art', $body);
        self::assertStringContainsString('<img class="cms-home__art" src="/media/info.webp"', $body);
    }

    public function testOnlinePlayersTableIsWrappedForMobileScrolling(): void
    {
        $view = new Environment(new FilesystemLoader(TemplatesDirectory::path()), [
            'cache' => false,
            'autoescape' => 'html',
        ]);

        $body = $view->render('home.twig', [
            'changelog_display' => 'hidden',
            'online_limit' => 48,
            'online_players' => [
                ['name' => 'Testname', 'level' => 80, 'zone_name' => 'Elwynn Forest'],
            ],
        ]);

        self::assertMatchesRegularExpression(
            '#<div class="cms-home__table-wrap">\s*<table class="cms-home__online-table">.*?</table>\s*</div>#s',
            $body
        );
    }

    private function renderHome(): string
    {
        return $this->renderTemplate('home.twig', [
            'changelog_display' => 'hidden',
        ]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderTemplate(string $template, array $data = []): string
    {
        $view = new Environment(new FilesystemLoader(TemplatesDirectory::path()), [
            'cache' => false,
            'autoescape' => 'html',
        ]);

        return $view->render($template, $data + [
            'asset_version' => 'test-version',
        ]);
    }
}
