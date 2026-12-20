<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Announcements;

use DateTimeImmutable;

/**
 * Announcement persistence for the announcements table.
 *
 * slug is unique and immutable: create() sets it and update()
 * never changes it. Callers that need a slug_taken answer
 * check findBySlug() first; the unique key is the backstop.
 * publishedAt null means draft. Datetimes are stored as UTC
 * 'Y-m-d H:i:s' strings. Implementations must use prepared
 * statements only.
 */
interface AnnouncementRepositoryInterface
{
    /**
     * Store one announcement and return its new row id.
     * created_at and updated_at both take $now.
     */
    public function create(
        string $slug,
        string $title,
        string $body,
        AnnouncementType $type,
        ?DateTimeImmutable $publishedAt,
        int $createdBy,
        DateTimeImmutable $now,
        ?string $footer = null,
    ): int;

    /**
     * Replace title, body, footer, type and publishedAt for one row
     * and refresh updated_at to the current UTC time. The
     * slug never changes. Returns true only when a stored
     * row actually changed.
     */
    public function update(
        int $id,
        string $title,
        string $body,
        AnnouncementType $type,
        ?DateTimeImmutable $publishedAt,
        ?string $footer = null,
    ): bool;

    /**
     * Delete one row. Deleting a missing id changes nothing.
     */
    public function delete(int $id): void;

    public function findById(int $id): ?AnnouncementRecord;

    public function findBySlug(string $slug): ?AnnouncementRecord;

    /**
     * Public listing: published rows only (published_at set
     * and not in the future, UTC), newest first.
     *
     * The limit must be between 1 and 200 inclusive and the
     * offset must be zero or greater; anything else raises
     * InvalidArgumentException.
     *
     * @return list<AnnouncementRecord>
     */
    public function listPublished(int $limit = 20, int $offset = 0): array;

    /**
     * Public listing of one type: published rows only (published_at
     * set and not in the future, UTC), newest first. Same limit and
     * offset guard as listPublished().
     *
     * @return list<AnnouncementRecord>
     */
    public function listPublishedByType(AnnouncementType $type, int $limit = 20, int $offset = 0): array;

    /**
     * Admin listing: every row including drafts, most
     * recently updated first, optionally limited to one type.
     * Same limit and offset guard as listPublished().
     *
     * @return list<AnnouncementRecord>
     */
    public function listAll(int $limit = 20, int $offset = 0, ?AnnouncementType $type = null): array;

    /**
     * Number of rows in the admin listing, honouring the same
     * optional type filter as listAll().
     */
    public function countAll(?AnnouncementType $type = null): int;
}
