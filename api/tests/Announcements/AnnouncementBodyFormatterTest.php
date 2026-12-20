<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Announcements;

use App\Announcements\AnnouncementBodyFormatter;
use PHPUnit\Framework\TestCase;

final class AnnouncementBodyFormatterTest extends TestCase
{
    public function testPlainTextIsEscapedAndKeepsLineBreaks(): void
    {
        self::assertSame(
            "Rates &lt;b&gt;raised&lt;/b&gt;<br>Second line",
            AnnouncementBodyFormatter::toHtml("Rates <b>raised</b>\nSecond line"),
        );
    }

    public function testInlineMarkersRenderTheirTags(): void
    {
        self::assertSame('<strong>bold</strong>', AnnouncementBodyFormatter::toHtml('**bold**'));
        self::assertSame('<em>star</em>', AnnouncementBodyFormatter::toHtml('*star*'));
        self::assertSame('<em>under</em>', AnnouncementBodyFormatter::toHtml('_under_'));
        self::assertSame('<u>line</u>', AnnouncementBodyFormatter::toHtml('__line__'));
        self::assertSame('<s>gone</s>', AnnouncementBodyFormatter::toHtml('~~gone~~'));
    }

    public function testTripleMarkersCombine(): void
    {
        self::assertSame(
            '<strong><em>both</em></strong>',
            AnnouncementBodyFormatter::toHtml('***both***'),
        );
        self::assertSame(
            '<strong><em><u>all</u></em></strong>',
            AnnouncementBodyFormatter::toHtml('___all___'),
        );
    }

    public function testCodeSpansKeepMarkersLiteral(): void
    {
        self::assertSame(
            '<code>**not bold**</code>',
            AnnouncementBodyFormatter::toHtml('`**not bold**`'),
        );
    }

    public function testBackslashEscapesSuppressMarkers(): void
    {
        self::assertSame('*literal*', AnnouncementBodyFormatter::toHtml('\*literal\*'));
    }

    public function testUnderscoresInsideWordsAreNotEmphasis(): void
    {
        self::assertSame('snake_case_name', AnnouncementBodyFormatter::toHtml('snake_case_name'));
    }

    public function testHtmlPayloadsNeverReachTheOutput(): void
    {
        $html = AnnouncementBodyFormatter::toHtml('<script>alert("x")</script>');

        self::assertStringNotContainsString('<script>', $html);
        self::assertSame('&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;', $html);
    }
}
