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

/**
 * The header renders its links in the stored nav.order, skipping
 * links an administrator has turned off.
 */
final class HeaderNavOrderTest extends TestCase
{
    public function testLinksFollowTheStoredOrder(): void
    {
        $nav = $this->nav('status.twig', ['nav_order' => 'map,connect,armory,boards,changelog']);

        self::assertLessThan(strpos($nav, 'href="/connect"'), strpos($nav, 'href="/map"'));
        self::assertLessThan(strpos($nav, 'href="/armory/search"'), strpos($nav, 'href="/map"'));
    }

    public function testTheDefaultOrderStartsWithConnect(): void
    {
        $nav = $this->nav('status.twig');

        self::assertLessThan(strpos($nav, 'href="/armory/search"'), strpos($nav, 'href="/connect"'));
        self::assertLessThan(strpos($nav, 'href="/boards"'), strpos($nav, 'href="/armory/search"'));
    }

    public function testADisabledLinkIsSkipped(): void
    {
        $nav = $this->nav('status.twig', ['nav_map_link' => false]);

        self::assertStringNotContainsString('href="/map"', $nav);
        self::assertStringContainsString('href="/connect"', $nav);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function nav(string $template, array $data = []): string
    {
        $view = new Environment(new FilesystemLoader(TemplatesDirectory::path()), [
            'cache' => false,
            'autoescape' => 'html',
        ]);

        $body = $view->render($template, $data);
        self::assertSame(1, preg_match('#<nav class="cms-header-nav".*?</nav>#s', $body, $matches), 'header nav rendered');

        return $matches[0];
    }
}
