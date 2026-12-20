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

/**
 * Renders the shared head metadata partial and checks its defaults,
 * overrides, robots switch and escaping.
 */
final class HeadMetaTemplateTest extends TestCase
{
    public function testDefaultsRenderTheCoreMetadata(): void
    {
        $body = $this->render();

        self::assertStringContainsString('<link rel="icon" type="image/svg+xml" href="/favicon.svg">', $body);
        self::assertStringContainsString('<meta name="description" content="Content management for your realm: announcements, player tools and account settings.">', $body);
        self::assertStringNotContainsString('rel="canonical"', $body);
        self::assertStringContainsString('<meta property="og:title" content="Your Realm">', $body);
        self::assertStringContainsString('<meta property="og:description" content="Content management for your realm: announcements, player tools and account settings.">', $body);
        self::assertStringContainsString('<meta property="og:type" content="website">', $body);
        self::assertStringContainsString('<meta name="twitter:card" content="summary">', $body);
        self::assertStringContainsString('<meta name="theme-color" content="#ffffff">', $body);
        self::assertStringContainsString('<meta name="robots" content="index, follow">', $body);
    }

    public function testOverridesReplaceTheDefaults(): void
    {
        $body = $this->render([
            'page_title' => 'Sign in',
            'meta_description' => 'Sign in to your account.',
            'canonical_url' => 'https://cms.example.test/auth/login',
            'theme_color' => '#17171a',
        ]);

        self::assertStringContainsString('<meta property="og:title" content="Sign in">', $body);
        self::assertStringContainsString('<meta property="og:description" content="Sign in to your account.">', $body);
        self::assertStringContainsString('<link rel="canonical" href="https://cms.example.test/auth/login">', $body);
        self::assertStringContainsString('<meta name="theme-color" content="#17171a">', $body);
        self::assertStringNotContainsString('Content management for your realm', $body);
    }

    public function testPageTitleFallsBackToTheBrandName(): void
    {
        $body = $this->render(['brand_name' => 'Test Realm']);

        self::assertStringContainsString('<meta property="og:title" content="Test Realm">', $body);
    }

    public function testNoindexSuppressesTheIndexRobotsTag(): void
    {
        $body = $this->render(['noindex' => true]);

        self::assertStringContainsString('<meta name="robots" content="noindex, nofollow">', $body);
        self::assertStringNotContainsString('<meta name="robots" content="index, follow">', $body);
    }

    public function testVariablesAreEscaped(): void
    {
        $body = $this->render([
            'page_title' => '<script>alert("x")</script>',
            'meta_description' => 'Fish & chips "today"',
            'canonical_url' => 'https://cms.example.test/?a=1&b="2"',
        ]);

        self::assertStringContainsString('&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;', $body);
        self::assertStringNotContainsString('<script>alert', $body);
        self::assertStringContainsString('Fish &amp; chips &quot;today&quot;', $body);
        self::assertStringContainsString('https://cms.example.test/?a=1&amp;b=&quot;2&quot;', $body);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function render(array $data = []): string
    {
        $view = Twig::create(TemplatesDirectory::path(), [
            'cache' => false,
            'autoescape' => 'html',
        ]);

        $response = $view->render((new ResponseFactory())->createResponse(), 'layout/_head_meta.twig', $data);

        return (string) $response->getBody();
    }
}
