<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Announcements;

use function count;

/**
 * Renders an announcement body as safe HTML.
 *
 * The text is escaped first, then a small inline subset is
 * applied: `code`, **bold**, *italic* or _italic_, __underline__,
 * ~~strikethrough~~ and backslash escapes. Line breaks become
 * <br>. Only the fixed tags produced here can reach the output,
 * so the result is safe to print unescaped.
 */
final class AnnouncementBodyFormatter
{
    private const string PLACEHOLDER_PATTERN = '/\x{E000}(\d+)\x{E001}/u';

    /**
     * Replacement order matters: triple markers run before
     * double and single ones so ***both*** is not split.
     *
     * @var array<string, string>
     */
    private const array REPLACEMENTS = [
        '/\*\*\*(.+?)\*\*\*/su' => '<strong><em>$1</em></strong>',
        '/___(.+?)___/su' => '<strong><em><u>$1</u></em></strong>',
        '/\*\*(.+?)\*\*/su' => '<strong>$1</strong>',
        '/(?<![A-Za-z0-9_])__(.+?)__(?![A-Za-z0-9_])/su' => '<u>$1</u>',
        '/~~(.+?)~~/su' => '<s>$1</s>',
        '/\*([^*\n]+)\*/u' => '<em>$1</em>',
        '/(?<![A-Za-z0-9_])_([^_\n]+)_(?![A-Za-z0-9_])/u' => '<em>$1</em>',
    ];

    public static function toHtml(string $text): string
    {
        /** @var list<string> $stashed */
        $stashed = [];
        $stash = static function (string $html) use (&$stashed): string {
            $stashed[] = $html;

            return "\u{E000}" . (count($stashed) - 1) . "\u{E001}";
        };
        $restore = static function (array $match) use (&$stashed): string {
            return $stashed[(int) $match[1]] ?? $match[0];
        };

        $escaped = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $escaped = preg_replace_callback(
            '/`([^`\n]+)`/',
            static fn (array $match): string => $stash('<code>' . $match[1] . '</code>'),
            $escaped,
        ) ?? $escaped;
        $escaped = preg_replace_callback('/\\\\([*_~`\\\\])/', static fn (array $match): string => $stash($match[1]), $escaped) ?? $escaped;

        $formatted = $escaped;
        foreach (self::REPLACEMENTS as $pattern => $replacement) {
            $formatted = preg_replace($pattern, $replacement, $formatted) ?? $formatted;
        }

        $restored = preg_replace_callback(self::PLACEHOLDER_PATTERN, $restore, $formatted) ?? $formatted;

        return str_replace(["\r\n", "\r", "\n"], '<br>', $restored);
    }
}
