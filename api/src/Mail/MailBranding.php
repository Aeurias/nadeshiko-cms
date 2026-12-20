<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Mail;

use Closure;

/**
 * Look and wording of themed mail.
 *
 * The defaults are neutral: a light grey header card, dark text and
 * no external images. A deployment overrides the colours, the asset
 * base for the shadow slices and the avatar through the MAIL_*
 * environment values, so the engine ships no realm branding.
 */
final readonly class MailBranding
{
    public function __construct(
        public string $siteName = 'Your Realm',
        public string $siteUrl = '',
        public string $privacyUrl = '',
        public string $assetBase = '',
        public string $headerBackground = '#f4f4f5',
        public string $headerText = '#111111',
        public string $headerBorder = '#e4e4e7',
        public string $bodyText = '#1d1d21',
        public string $mutedText = '#a1a1aa',
        public string $linkText = '#52525b',
        public string $cardBorder = '#e5e8ec',
        public string $buttonBackground = '#111111',
        public string $buttonText = '#ffffff',
        public ?string $avatarUrl = null,
        public string $fontStack = "Inter,-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif",
        public string $brandFontStack = "Inter,-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif",
        public string $brandFontUrl = '',
    ) {
    }

    /**
     * @param Closure(string): string $env
     */
    public static function fromEnvironment(Closure $env, string $siteName): self
    {
        $siteUrl = rtrim(trim($env('APP_URL')), '/');
        $assetBase = rtrim(trim($env('MAIL_ASSET_BASE')), '/');
        $avatar = trim($env('MAIL_AVATAR_URL'));

        $defaults = new self();

        return new self(
            siteName: $siteName,
            siteUrl: $siteUrl,
            privacyUrl: $siteUrl === '' ? '' : $siteUrl . '/privacy',
            assetBase: $assetBase,
            headerBackground: self::value($env, 'MAIL_HEADER_COLOR', $defaults->headerBackground),
            headerText: self::value($env, 'MAIL_HEADER_TEXT_COLOR', $defaults->headerText),
            headerBorder: self::value($env, 'MAIL_HEADER_BORDER_COLOR', $defaults->headerBorder),
            bodyText: self::value($env, 'MAIL_BODY_TEXT_COLOR', $defaults->bodyText),
            mutedText: self::value($env, 'MAIL_MUTED_TEXT_COLOR', $defaults->mutedText),
            linkText: self::value($env, 'MAIL_LINK_TEXT_COLOR', $defaults->linkText),
            cardBorder: self::value($env, 'MAIL_CARD_BORDER_COLOR', $defaults->cardBorder),
            buttonBackground: self::value($env, 'MAIL_BUTTON_COLOR', $defaults->buttonBackground),
            buttonText: self::value($env, 'MAIL_BUTTON_TEXT_COLOR', $defaults->buttonText),
            avatarUrl: $avatar === '' ? null : $avatar,
            brandFontStack: self::value($env, 'MAIL_BRAND_FONT_STACK', $defaults->brandFontStack),
            brandFontUrl: trim($env('MAIL_BRAND_FONT_URL')),
        );
    }

    /**
     * @param Closure(string): string $env
     */
    private static function value(Closure $env, string $name, string $fallback): string
    {
        $value = trim($env($name));

        return $value === '' ? $fallback : $value;
    }
}
