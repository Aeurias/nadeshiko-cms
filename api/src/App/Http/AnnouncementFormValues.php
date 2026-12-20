<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Announcements\AnnouncementRecord;
use App\Announcements\AnnouncementType;

/**
 * Parsed and validated admin announcement form fields.
 *
 * fromArray() returns null for the same inputs the handler used
 * to answer with 400 invalid_announcement: an unknown type, a
 * blank or oversized title, a blank or non-UTF-8 body, a
 * malformed id, or a new entry whose slug breaks SLUG_PATTERN.
 * On an update the slug field is ignored, exactly as before.
 */
final readonly class AnnouncementFormValues
{
    private function __construct(
        public string $title,
        public string $body,
        public AnnouncementType $type,
        public bool $published,
        public ?int $id,
        public string $slug,
        public ?string $footer,
    ) {
    }

    /**
     * @param array<string, mixed> $values
     */
    public static function fromArray(array $values): ?self
    {
        $title = trim(HttpSupport::stringValue($values, 'title'));
        $body = trim(HttpSupport::stringValue($values, 'body'));
        $footer = trim(HttpSupport::stringValue($values, 'footer'));
        $type = AnnouncementType::tryFrom(trim(HttpSupport::stringValue($values, 'type')));
        if ($type === null
            || mb_strlen($title, 'UTF-8') < 1
            || mb_strlen($title, 'UTF-8') > AnnouncementRecord::TITLE_MAX_CODE_POINTS
            || $body === ''
            || !mb_check_encoding($body, 'UTF-8')
            || mb_strlen($footer, 'UTF-8') > AnnouncementRecord::FOOTER_MAX_CODE_POINTS
            || !mb_check_encoding($footer, 'UTF-8')) {
            return null;
        }

        $id = self::requestedId($values);
        if ($id === 0) {
            return null;
        }

        $slug = trim(HttpSupport::stringValue($values, 'slug'));
        if ($id === null && preg_match(AnnouncementRecord::SLUG_PATTERN, $slug) !== 1) {
            return null;
        }

        return new self(
            title: $title,
            body: $body,
            type: $type,
            published: self::checkboxChecked($values),
            id: $id,
            slug: $slug,
            footer: $footer === '' ? null : $footer,
        );
    }

    /**
     * The hidden id field of the admin forms: empty means
     * create. Returns null for empty, the id for a positive
     * decimal, and 0 for anything else so callers can tell
     * "invalid" apart from "create".
     *
     * @param array<string, mixed> $values
     */
    public static function requestedId(array $values): ?int
    {
        $raw = trim(HttpSupport::stringValue($values, 'id'));
        if ($raw === '') {
            return null;
        }

        if (!ctype_digit($raw)) {
            return 0;
        }

        $id = (int) $raw;

        return $id > 0 ? $id : 0;
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function checkboxChecked(array $values): bool
    {
        $value = $values['published'] ?? null;
        if (is_int($value)) {
            return $value === 1;
        }

        if (!is_string($value)) {
            return false;
        }

        return in_array(trim($value), ['1', 'on', 'true', 'yes'], true);
    }
}
