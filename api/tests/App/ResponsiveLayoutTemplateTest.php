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
            strpos($body, 'href="/assets/css/fonts.css"')
        );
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
        $view = new Environment(new FilesystemLoader(TemplatesDirectory::path()), [
            'cache' => false,
            'autoescape' => 'html',
        ]);

        return $view->render('home.twig', [
            'asset_version' => 'test-version',
            'changelog_display' => 'hidden',
        ]);
    }
}
