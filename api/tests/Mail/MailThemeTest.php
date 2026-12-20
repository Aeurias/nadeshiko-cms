<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Mail;

use App\Mail\MailBranding;
use App\Mail\MailTheme;
use PHPUnit\Framework\TestCase;

final class MailThemeTest extends TestCase
{
    private function theme(): MailTheme
    {
        return new MailTheme(new MailBranding(
            siteName: 'Example Realm',
            siteUrl: 'https://cms.example.com',
            privacyUrl: 'https://cms.example.com/privacy',
            assetBase: 'https://cms.example.com/mail',
            avatarUrl: 'https://cms.example.com/mail/avatar.png',
        ));
    }

    public function testLayoutCarriesHeaderBodyFooterAndShadows(): void
    {
        $html = $this->theme()->layout($this->theme()->paragraph('Hello there.'));

        self::assertStringContainsString('Example Realm', $html);
        self::assertStringContainsString('https://cms.example.com/privacy', $html);
        self::assertStringContainsString('mail-shadow-left.png', $html);
        self::assertStringContainsString('mail-shadow-bottom.png', $html);
        self::assertStringContainsString('avatar.png', $html);
        self::assertStringContainsString('Hello there.', $html);
        self::assertStringStartsWith('<!doctype html>', $html);
    }

    public function testLayoutWithoutAssetBaseEmitsNoImageColumns(): void
    {
        $theme = new MailTheme(new MailBranding(siteName: 'Example Realm'));

        $html = $theme->layout($theme->paragraph('No images here.'));

        self::assertStringNotContainsString('mail-shadow', $html);
        self::assertStringNotContainsString('<img', $html);
    }

    public function testTextIsEscaped(): void
    {
        $html = $this->theme()->layout($this->theme()->paragraph('<script>alert(1)</script> & "quotes"'));

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringContainsString('&amp;', $html);
        self::assertStringContainsString('&quot;quotes&quot;', $html);
    }

    public function testActionRendersALinkWithTheBrandedColours(): void
    {
        $html = $this->theme()->action('Open me', 'https://cms.example.com/action?token=abc');

        self::assertStringContainsString('href="https://cms.example.com/action?token=abc"', $html);
        self::assertStringContainsString('Open me', $html);
        self::assertStringContainsString('background-color:#111111', $html);
    }

    public function testActionEscapesTheUrl(): void
    {
        $html = $this->theme()->action('Open me', 'https://cms.example.com/?a=1&b="2"');

        self::assertStringContainsString('a=1&amp;b=', $html);
        self::assertStringNotContainsString('"2"', $html);
    }
}
