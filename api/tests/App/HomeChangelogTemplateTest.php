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
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Views\Twig;

final class HomeChangelogTemplateTest extends TestCase
{
    public function testFullModeShowsTheMetaTitleAndDescription(): void
    {
        $body = $this->render('full');

        self::assertStringContainsString('Server changelog', $body);
        self::assertStringContainsString('20 December 2026', $body);
        self::assertStringContainsString('Changelog', $body);
        self::assertStringContainsString('Meow', $body);
        self::assertStringContainsString('o_o', $body);
        self::assertStringNotContainsString('cms-home__changelog-item--title-only', $body);
    }

    public function testEachEntryLinksToTheFullChangelog(): void
    {
        foreach (['full', 'title'] as $display) {
            $body = $this->render($display);

            self::assertMatchesRegularExpression(
                '/<a class="cms-home__changelog-link" href="\/changelog">/u',
                $body,
                "The {$display} entry is not a link to the changelog"
            );
            self::assertSame(
                1,
                substr_count($body, 'cms-home__changelog-link'),
                "Unexpected link count in {$display} mode"
            );
        }
    }

    public function testTitleModeShowsOnlyTheTitle(): void
    {
        $body = $this->render('title');

        self::assertStringContainsString('Server changelog', $body);
        self::assertStringContainsString('cms-home__changelog-item--title-only', $body);
        self::assertStringContainsString('Meow', $body);
        self::assertStringNotContainsString('20 December 2026', $body);
        self::assertStringNotContainsString('o_o', $body);
    }

    public function testHiddenModeOmitsTheChangelogSection(): void
    {
        $body = $this->render('hidden');

        self::assertStringNotContainsString('Server changelog', $body);
        self::assertStringNotContainsString('Meow', $body);
    }

    private function render(string $display): string
    {
        $view = Twig::create(TemplatesDirectory::path(), [
            'cache' => false,
            'autoescape' => 'html',
        ]);

        $response = $view->render((new ResponseFactory())->createResponse(), 'home.twig', [
            'changelog_display' => $display,
            'announcements_enabled' => true,
            'announcements' => [
                [
                    'slug' => 'meow',
                    'title' => 'Meow',
                    'type' => 'Changelog',
                    'published_at' => '20 December 2026',
                    'excerpt' => 'o_o',
                ],
            ],
        ]);

        return (string) $response->getBody();
    }
}
