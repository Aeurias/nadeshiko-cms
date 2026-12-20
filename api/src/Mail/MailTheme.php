<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Mail;

/**
 * The house mail layout: a header card, a body card with a footer
 * row, and optional shadow slices for clients that keep the table
 * structure.
 *
 * Ported from the contact form layout so the CMS mail, the panel
 * mail and the contact form share one look. Every value comes from
 * MailBranding, so the engine stays neutral and a deployment themes
 * it through the environment.
 */
final readonly class MailTheme
{
    public function __construct(private MailBranding $branding)
    {
    }

    public function branding(): MailBranding
    {
        return $this->branding;
    }

    public function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function heading(string $text): string
    {
        return sprintf(
            '<p style="margin:0 0 12px;%sfont-size:18px;font-weight:600;line-height:1.4;">%s</p>',
            $this->paragraphStyle(),
            $this->escape($text),
        );
    }

    public function paragraph(string $text): string
    {
        return sprintf(
            '<p style="margin:0 0 12px;%s">%s</p>',
            $this->paragraphStyle(),
            $this->escape($text),
        );
    }

    public function action(string $label, string $url): string
    {
        return sprintf(
            '<table role="presentation" align="center" cellpadding="0" cellspacing="0" style="margin:20px auto 4px;"><tr>'
            . '<td align="center" style="background-color:%s;border-radius:2px;">'
            . '<a href="%s" target="_blank" style="display:inline-block;padding:10px 18px;color:%s;font-family:%s;font-size:14px;font-weight:600;text-decoration:none;">%s</a>'
            . '</td></tr></table>',
            $this->branding->buttonBackground,
            $this->escape($url),
            $this->branding->buttonText,
            $this->branding->fontStack,
            $this->escape($label),
        );
    }

    /**
     * The panel's subcopy: a divider, then the muted fallback line
     * with the URL as an underlined link.
     */
    public function subcopy(string $label, string $url): string
    {
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:24px 0 0;"><tr>'
            . '<td style="border-top:1px solid #f0f0f2;height:1px;line-height:1px;font-size:1px;">&nbsp;</td></tr></table>'
            . sprintf(
                '<p style="margin:16px 0 0;color:%s;font-family:%s;font-size:13px;line-height:1.6;">If you\'re having trouble clicking the "%s" button, copy and paste the URL below into your web browser: '
                . '<a href="%s" style="color:%s;text-decoration:underline;">%s</a></p>',
                $this->branding->mutedText,
                $this->branding->fontStack,
                $this->escape($label),
                $this->escape($url),
                $this->branding->mutedText,
                $this->escape($url),
            );
    }

    public function layout(string $bodyHtml): string
    {
        $fontFace = '';
        $brandClass = '';
        if ($this->branding->brandFontUrl !== '') {
            $families = explode(',', $this->branding->brandFontStack);
            $family = trim($families[0], " \t\"'");
            $fontFace = sprintf(
                "@font-face{font-family:'%s';font-style:normal;font-weight:400;font-display:swap;src:url('%s') format('woff2');}",
                $this->escape($family),
                $this->escape($this->branding->brandFontUrl),
            );
            // The panel keeps a class beside the inline style, so a
            // client that sanitises one still sees the other.
            $brandClass = sprintf(
                ".brand-font{font-family:'%s','Inter',-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif !important;}",
                $this->escape($family),
            );
        }

        return "<!doctype html>\n<html lang=\"en\">\n<head>\n"
            . "<meta charset=\"UTF-8\" />\n"
            . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1.0\" />\n"
            . "<meta name=\"color-scheme\" content=\"light\" />\n"
            . "<meta name=\"supported-color-schemes\" content=\"light\" />\n"
            . '<style>' . $fontFace . $brandClass . '@media only screen and (max-width:600px){.inner-body,.header-card{width:100% !important;}}</style>' . "\n"
            . "</head>\n"
            . '<body style="box-sizing:border-box;margin:0;padding:0;width:100% !important;background-color:#f2f4f7;color:' . $this->branding->bodyText . ';font-family:' . $this->branding->fontStack . ';line-height:1.4;-webkit-text-size-adjust:none;">'
            . "\n" . $this->cardTable($this->headerCard(), 88, 12) . "\n"
            . $this->cardTable($this->bodyCard($bodyHtml), 0, 40) . "\n"
            . "</body>\n</html>";
    }

    private function paragraphStyle(): string
    {
        return 'color:' . $this->branding->bodyText . ';font-family:' . $this->branding->fontStack
            . ';font-size:15px;line-height:1.6;';
    }

    private function headerCard(): string
    {
        $wordmark = $this->escape($this->branding->siteName);
        $inner = '<a class="brand-font" href="' . $this->escape($this->branding->siteUrl) . '" target="_blank" style="display:inline-block;text-decoration:none;color:'
            . $this->branding->headerText . ';font-family:' . $this->branding->brandFontStack
            . ';font-size:48px;font-weight:normal;letter-spacing:-0.8px;line-height:1;vertical-align:middle;">'
            . $wordmark . '</a>';

        return '<table class="header-card" align="center" width="570" height="88" cellpadding="0" cellspacing="0" role="presentation" '
            . 'style="width:570px;height:88px;margin:0 auto;background-color:' . $this->branding->headerBackground
            . ';border:1px solid ' . $this->branding->headerBorder . ';border-radius:2px 2px 0 0;">'
            . '<tr><td align="center" valign="middle" height="88" style="height:88px;padding:0 20px;text-align:center;vertical-align:middle;">'
            . $inner . '</td></tr></table>';
    }

    private function bodyCard(string $bodyHtml): string
    {
        return '<table class="inner-body" align="center" width="570" cellpadding="0" cellspacing="0" role="presentation" '
            . 'style="width:570px;margin:0 auto;background-color:#ffffff;border:1px solid ' . $this->branding->cardBorder
            . ';border-radius:2px 2px 0 0;">'
            . '<tr><td style="padding:36px 36px 28px 36px;background-color:#ffffff;font-family:' . $this->branding->fontStack . ';">'
            . $bodyHtml . '</td></tr>'
            . '<tr><td style="padding:0;border-top:1px solid #f0f0f2;height:1px;line-height:1px;font-size:1px;">&nbsp;</td></tr>'
            . '<tr><td style="padding:0;">' . $this->footerRow() . '</td></tr>'
            . '</table>';
    }

    private function footerRow(): string
    {
        $avatar = $this->branding->avatarUrl === null ? '' : sprintf(
            '<a href="%s" target="_blank" style="display:inline-block;text-decoration:none;vertical-align:bottom;line-height:0;">'
            . '<img src="%s" alt="%s" width="80" height="80" style="display:block;border:0;vertical-align:bottom;margin-top:-11px;margin-bottom:-1px;width:80px;height:80px;" /></a>',
            $this->escape($this->branding->siteUrl),
            $this->escape($this->branding->avatarUrl),
            $this->escape($this->branding->siteName),
        );
        $siteLabel = $this->branding->siteName;
        if ($this->branding->siteUrl !== '') {
            $host = parse_url($this->branding->siteUrl, PHP_URL_HOST);
            if (is_string($host) && $host !== '') {
                $siteLabel = $host;
            }
        }
        $siteLink = $this->branding->siteUrl === '' ? $this->escape($siteLabel) : sprintf(
            '<a href="%s" target="_blank" style="display:inline-block;color:%s;font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,\'Liberation Mono\',\'Courier New\',monospace;font-size:11px;text-decoration:none;letter-spacing:0.3px;line-height:1;vertical-align:middle;">%s</a>',
            $this->escape($this->branding->siteUrl),
            $this->branding->mutedText,
            $this->escape($siteLabel),
        );
        $privacy = $this->branding->privacyUrl === '' ? '' : sprintf(
            '<a href="%s" target="_blank" style="display:inline-block;color:%s;font-family:%s;font-size:12px;font-weight:500;text-decoration:none;line-height:1;vertical-align:middle;">Privacy</a>',
            $this->escape($this->branding->privacyUrl),
            $this->branding->linkText,
            $this->branding->fontStack,
        );

        return '<table role="presentation" width="100%" height="70" cellpadding="0" cellspacing="0" style="width:100%;height:70px;">'
            . '<tr>'
            . '<td align="left" valign="bottom" height="70" style="line-height:0;font-size:0;width:32%;padding:0 0 0 36px;height:70px;vertical-align:bottom;">' . $avatar . '</td>'
            . '<td align="center" valign="middle" height="70" style="width:36%;height:70px;vertical-align:middle;text-align:center;padding:0;line-height:1;">' . $siteLink . '</td>'
            . '<td align="right" valign="middle" height="70" style="width:32%;height:70px;vertical-align:middle;text-align:right;padding:0 36px 0 0;line-height:1;">' . $privacy . '</td>'
            . '</tr></table>';
    }

    /**
     * One 610px table with the shadow columns around a 570px card,
     * the house Gmail treatment. The shadows are emitted only when an
     * asset base is configured, because they are images.
     */
    private function cardTable(string $cardHtml, int $topHeight, int $bottomSpacer): string
    {
        $hasShadows = $this->branding->assetBase !== '';
        $left = $hasShadows ? $this->shadowColumn('left') : '';
        $right = $hasShadows ? $this->shadowColumn('right') : '';
        $topSpacer = $topHeight > 0
            ? '<tr><td height="32" style="height:32px;line-height:32px;font-size:32px;background-color:#f2f4f7;mso-line-height-rule:exactly;">&nbsp;</td></tr>'
            : '';
        $bottom = $hasShadows
            ? '<tr><td colspan="3" width="610" height="36" style="width:610px;height:36px;line-height:0;font-size:0;padding:0;">'
                . '<img src="' . $this->escape($this->branding->assetBase) . '/mail-shadow-bottom.png" width="610" height="36" alt="" style="display:block;width:610px;height:36px;border:0;outline:none;margin:0 auto;" /></td></tr>'
            : '';

        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f2f4f7;width:100%;margin:0;padding:0;">'
            . $topSpacer
            . '<tr><td align="center" style="padding:0;">'
            . '<table align="center" width="610" cellpadding="0" cellspacing="0" role="presentation" style="width:610px;max-width:100%;margin:0 auto;border-collapse:collapse;border:0;">'
            . '<tr>' . $left . '<td width="570" style="width:570px;padding:0;">' . $cardHtml . '</td>' . $right . '</tr>'
            . $bottom
            . '</table></td></tr>'
            . '<tr><td height="' . $bottomSpacer . '" style="height:' . $bottomSpacer . 'px;line-height:' . $bottomSpacer . 'px;font-size:' . $bottomSpacer . 'px;background-color:#f2f4f7;mso-line-height-rule:exactly;">&nbsp;</td></tr>'
            . '</table>';
    }

    private function shadowColumn(string $side): string
    {
        $base = $this->escape($this->branding->assetBase);
        $top = $side === 'left' ? 'mail-shadow-left-top.png' : 'mail-shadow-right-top.png';
        $repeat = $side === 'left' ? 'mail-shadow-left.png' : 'mail-shadow-right.png';
        $position = $side === 'left' ? 'right top' : 'left top';

        return '<td width="20" valign="top" style="width:20px;line-height:0;font-size:0;padding:0;background-image:url(\'' . $base . '/' . $repeat . '\');background-repeat:repeat-y;background-position:' . $position . ';">'
            . '<img src="' . $base . '/' . $top . '" width="20" height="30" alt="" style="display:block;width:20px;height:30px;border:0;" /></td>';
    }
}
