<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Announcements\AnnouncementBodyFormatter;
use App\Announcements\AnnouncementRecord;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Listing helpers shared by the public and admin announcement pages.
 *
 * The page size and offset ceiling live here so the handler and the
 * templates stay in step. An offset is rejected rather than clamped
 * when it is not a whole number inside the repository maximum.
 * Item arrays, status labels and dates are built here so the handler
 * stays a router over the repository.
 */
final class AnnouncementListing
{
    public const int LIMIT = 20;

    public const int MAX_OFFSET = 10000;

    /**
     * Listing offset from the query string: absent means the first
     * page, and anything that is not a whole number between 0 and
     * the repository maximum is rejected rather than passed on.
     */
    public static function offsetFromQuery(ServerRequestInterface $request): ?int
    {
        $value = $request->getQueryParams()['offset'] ?? null;
        if ($value === null) {
            return 0;
        }

        if (is_int($value)) {
            return $value >= 0 && $value <= self::MAX_OFFSET ? $value : null;
        }

        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '' || !ctype_digit($trimmed)) {
            return null;
        }

        $offset = (int) $trimmed;

        return $offset <= self::MAX_OFFSET ? $offset : null;
    }

    /**
     * @return array{title: string, slug: string, type: string, type_label: string, published_date: string, published_time: string}
     */
    public static function publicItem(AnnouncementRecord $record): array
    {
        return [
            'title' => $record->title,
            'slug' => $record->slug,
            'type' => $record->type->value,
            'type_label' => $record->type->label(),
            'published_date' => self::formatDate($record->publishedAt),
            'published_time' => self::formatDateTime($record->publishedAt),
        ];
    }

    /**
     * The body and optional footer as plain text plus their
     * formatted, already-escaped HTML, for the public pages.
     *
     * @return array{body: string, body_html: string, footer: ?string, footer_html: ?string}
     */
    public static function renderedBody(AnnouncementRecord $record): array
    {
        return [
            'body' => $record->body,
            'body_html' => AnnouncementBodyFormatter::toHtml($record->body),
            'footer' => $record->footer,
            'footer_html' => $record->footer === null ? null : AnnouncementBodyFormatter::toHtml($record->footer),
        ];
    }

    /**
     * @return array{
     *     id: int,
     *     slug: string,
     *     title: string,
     *     body: string,
     *     footer: string,
     *     type: string,
     *     type_label: string,
     *     published: bool,
     *     published_date: string,
     *     published_time: string,
     *     status_label: string
     * }
     */
    public static function adminItem(AnnouncementRecord $record, DateTimeImmutable $now): array
    {
        return [
            'id' => $record->id,
            'slug' => $record->slug,
            'title' => $record->title,
            'body' => $record->body,
            'footer' => $record->footer ?? '',
            'type' => $record->type->value,
            'type_label' => $record->type->label(),
            'published' => self::isPubliclyVisible($record, $now),
            'published_date' => self::formatDate($record->publishedAt),
            'published_time' => self::formatDateTime($record->publishedAt),
            'status_label' => self::statusLabel($record->publishedAt, $now),
        ];
    }

    public static function isPubliclyVisible(AnnouncementRecord $record, DateTimeImmutable $now): bool
    {
        return $record->publishedAt !== null && $record->publishedAt <= $now;
    }

    public static function previousOffset(int $offset): ?int
    {
        return $offset === 0 ? null : max(0, $offset - self::LIMIT);
    }

    public static function nextOffset(int $offset, bool $hasNext): ?int
    {
        return $hasNext && $offset + self::LIMIT <= self::MAX_OFFSET
            ? $offset + self::LIMIT
            : null;
    }

    private static function statusLabel(?DateTimeImmutable $publishedAt, DateTimeImmutable $now): string
    {
        if ($publishedAt === null) {
            return 'Draft';
        }

        return $publishedAt > $now ? 'Scheduled' : 'Published';
    }

    private static function formatDate(?DateTimeImmutable $timestamp): string
    {
        if ($timestamp === null) {
            return '';
        }

        return $timestamp->setTimezone(new DateTimeZone('UTC'))->format('j F Y');
    }

    /**
     * Exact publish moment for the date tooltips, empty when the
     * entry has no publish time yet.
     */
    private static function formatDateTime(?DateTimeImmutable $timestamp): string
    {
        if ($timestamp === null) {
            return '';
        }

        return $timestamp->setTimezone(new DateTimeZone('UTC'))->format('j F Y, H:i') . ' UTC';
    }
}
