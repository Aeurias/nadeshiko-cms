<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Announcements;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * One stored announcement row, as the repository keeps it.
 *
 * slug must match SLUG_PATTERN: a lowercase letter or digit,
 * then 1 to 79 lowercase letters, digits or hyphens, so a slug
 * is 2 to 80 characters and always fits the VARCHAR(80)
 * column. It is the stable public URL key and never changes
 * after creation. title is trimmed and must be 1 to 160
 * characters. body is plain text, trimmed at the edges, and
 * must not be blank; templates render it escaped, never as
 * HTML. A null publishedAt is a draft; a future publishedAt
 * is a scheduled entry. createdBy is a plain copy of
 * acore_auth.account.id.
 */
final readonly class AnnouncementRecord
{
    public const string SLUG_PATTERN = '/\A[a-z0-9][a-z0-9-]{1,79}\z/';

    public const int TITLE_MAX_CODE_POINTS = 160;

    public const int FOOTER_MAX_CODE_POINTS = 200;

    public string $slug;

    public string $title;

    public string $body;

    public ?string $footer;

    public function __construct(
        public int $id,
        string $slug,
        string $title,
        string $body,
        public AnnouncementType $type,
        public ?DateTimeImmutable $publishedAt,
        public int $createdBy,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
        ?string $footer = null,
    ) {
        if ($this->id < 1) {
            throw new InvalidArgumentException('Announcement id must be positive.');
        }

        if ($this->createdBy < 1) {
            throw new InvalidArgumentException('Announcement creator account id must be positive.');
        }

        $this->slug = self::normaliseSlug($slug);
        $this->title = self::normaliseTitle($title);
        $this->body = self::normaliseBody($body);
        $this->footer = self::normaliseFooter($footer);
    }

    private static function normaliseSlug(string $slug): string
    {
        $trimmed = trim($slug);
        if (preg_match(self::SLUG_PATTERN, $trimmed) !== 1) {
            throw new InvalidArgumentException('Invalid announcement slug.');
        }

        return $trimmed;
    }

    private static function normaliseTitle(string $title): string
    {
        $trimmed = trim($title);
        $length = mb_strlen($trimmed, 'UTF-8');
        if ($length < 1 || $length > self::TITLE_MAX_CODE_POINTS) {
            throw new InvalidArgumentException('Announcement title must be between 1 and 160 characters.');
        }

        return $trimmed;
    }

    private static function normaliseBody(string $body): string
    {
        $trimmed = trim($body);
        if ($trimmed === '' || !mb_check_encoding($trimmed, 'UTF-8')) {
            throw new InvalidArgumentException('Announcement body must not be blank or invalid.');
        }

        return $trimmed;
    }

    private static function normaliseFooter(?string $footer): ?string
    {
        $trimmed = trim($footer ?? '');
        if ($trimmed === '') {
            return null;
        }

        if (mb_strlen($trimmed, 'UTF-8') > self::FOOTER_MAX_CODE_POINTS || !mb_check_encoding($trimmed, 'UTF-8')) {
            throw new InvalidArgumentException('Announcement footer must be valid text of at most 200 characters.');
        }

        return $trimmed;
    }
}
