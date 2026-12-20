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
 * Renders the auth templates as the handlers would and checks the
 * panel-parity composition plus the variable contract of each page.
 */
final class AuthTemplatesTest extends TestCase
{
    public function testLoginMatchesThePanelComposition(): void
    {
        $body = $this->render('auth/login.twig', [
            'brand_name' => 'Test Realm',
            'csrf_token' => 'test-csrf-token',
            'return_path' => '/profile/security-activity',
            'turnstile_site_key' => 'test-site-key',
            'oauth_providers' => ['google', 'github', 'discord', 'steam'],
        ]);

        self::assertStringContainsString('<p class="cms-auth-wordmark">Test Realm</p>', $body);
        self::assertStringContainsString('<h1 class="cms-auth-card__title" id="sign-in-heading">Sign in</h1>', $body);
        self::assertStringContainsString('<p class="cms-auth-subline">or <a href="/auth/register">sign up for an account</a></p>', $body);

        self::assertStringContainsString('cms-auth-card--footnote', $body);
        self::assertStringContainsString('for="username">Username</label>', $body);
        self::assertStringContainsString('href="/auth/password/forgot">Forgot password?</a>', $body);

        self::assertStringContainsString('class="cms-auth-input-group"', $body);
        self::assertStringContainsString('data-password-toggle="password"', $body);
        self::assertStringContainsString('aria-pressed="false"', $body);

        self::assertStringContainsString('aria-label="Continue with Google"', $body);
        self::assertStringContainsString('aria-label="Continue with GitHub"', $body);
        self::assertStringContainsString('aria-label="Continue with Discord"', $body);
        self::assertStringContainsString('aria-label="Continue with Steam"', $body);
        self::assertStringContainsString('href="/auth/oauth/google"', $body);
        self::assertStringContainsString('href="/auth/oauth/steam/start"', $body);

        self::assertStringContainsString('id="passkey-login-button"', $body);
        self::assertStringContainsString('Authenticate using a passkey', $body);
        self::assertStringContainsString('class="cms-auth-passkey__icon"', $body);

        self::assertStringContainsString('Protected by Cloudflare Turnstile', $body);
        self::assertStringContainsString('https://www.cloudflare.com/privacypolicy/', $body);
        self::assertStringContainsString('https://developers.cloudflare.com/cloudflare-challenges/troubleshooting/challenge-solve-issues/', $body);
    }

    public function testLoginDropsThePanelExtrasWhenTheyAreNotConfigured(): void
    {
        $body = $this->render('auth/login.twig', ['csrf_token' => 'test-csrf-token']);

        self::assertStringNotContainsString('cms-auth-card--footnote', $body);
        self::assertStringNotContainsString('cms-auth-turnstile', $body);
        self::assertStringNotContainsString('cms-auth-oauth', $body);
        self::assertStringNotContainsString('oauth-provider-link', $body);
    }

    public function testLoginShowsOnlyTheEnabledProviders(): void
    {
        $body = $this->render('auth/login.twig', [
            'csrf_token' => 'test-csrf-token',
            'oauth_providers' => ['google'],
        ]);

        self::assertStringContainsString('aria-label="Continue with Google"', $body);
        self::assertStringNotContainsString('Continue with GitHub', $body);
        self::assertStringNotContainsString('Continue with Discord', $body);
        self::assertStringNotContainsString('Continue with Steam', $body);
    }

    public function testLoginRendersHeaderlessAndFooterless(): void
    {
        $body = $this->render('auth/login.twig', ['csrf_token' => 'test-csrf-token']);

        self::assertStringNotContainsString('href="/"', $body);
        self::assertStringNotContainsString('Licensed under the EUPL', $body);
    }

    public function testLoginEscapesTheWordmark(): void
    {
        $body = $this->render('auth/login.twig', [
            'brand_name' => '<script>alert(1)</script>',
            'csrf_token' => 'test-csrf-token',
        ]);

        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $body);
        self::assertStringNotContainsString('<script>alert(1)</script>', $body);
    }

    public function testEveryAuthTemplateRendersTheCardAndWordmark(): void
    {
        $templates = [
            'auth/login.twig',
            'auth/register.twig',
            'auth/forgot.twig',
            'auth/reset.twig',
            'auth/claim.twig',
            'auth/message.twig',
            'auth/password-change.twig',
            'auth/email-change.twig',
        ];

        foreach ($templates as $template) {
            $body = $this->render($template, [
                'brand_name' => 'Test Realm',
                'csrf_token' => 'test-csrf-token',
            ]);

            self::assertStringContainsString('cms-auth-page cms-auth-page--panel', $body, $template);
            self::assertStringContainsString('cms-auth-card', $body, $template);
            self::assertStringContainsString('<p class="cms-auth-wordmark">Test Realm</p>', $body, $template);
            self::assertStringContainsString('cms-auth-card__title', $body, $template);
            self::assertStringNotContainsString('Licensed under the EUPL', $body, $template);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function render(string $template, array $data = []): string
    {
        $view = Twig::create(TemplatesDirectory::path(), [
            'cache' => false,
            'autoescape' => 'html',
        ]);

        $response = $view->render((new ResponseFactory())->createResponse(), $template, $data);

        return (string) $response->getBody();
    }
}
