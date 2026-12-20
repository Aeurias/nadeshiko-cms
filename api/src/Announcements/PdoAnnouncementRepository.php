<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Announcements;

use App\Database\PdoValueMapping;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * PDO persistence for announcements in wow_cms.
 *
 * Prepared statements only, one query per method. Datetimes
 * are stored as UTC 'Y-m-d H:i:s' strings, matching the
 * DATETIME columns in database/015_announcements.sql. The
 * public listing compares published_at with UTC_TIMESTAMP()
 * inside MariaDB, so a row shown depends on the database
 * clock, never on a caller-supplied time. updated_at is
 * refreshed with UTC_TIMESTAMP() on every update. There is
 * no foreign key to acore_auth: created_by is a plain copy.
 */
final class PdoAnnouncementRepository implements AnnouncementRepositoryInterface
{
    use PdoValueMapping;

    private const MAX_LIST_LIMIT = 200;

    private const MAX_LIST_OFFSET = 10000;

    public function __construct(
        private readonly PDO $pdo,
    ) {
    }

    public function create(
        string $slug,
        string $title,
        string $body,
        AnnouncementType $type,
        ?DateTimeImmutable $publishedAt,
        int $createdBy,
        DateTimeImmutable $now,
        ?string $footer = null,
    ): int {
        // The candidate record only normalises and validates
        // the fields; its placeholder id is never stored.
        $record = new AnnouncementRecord(
            id: 1,
            slug: $slug,
            title: $title,
            body: $body,
            type: $type,
            publishedAt: $publishedAt,
            createdBy: $createdBy,
            createdAt: $now,
            updatedAt: $now,
            footer: $footer,
        );

        $statement = $this->pdo->prepare(
            'INSERT INTO announcements'
            . ' (slug, title, body, footer, type, published_at, created_by, created_at, updated_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        );
        $statement->bindValue(1, $record->slug, PDO::PARAM_STR);
        $statement->bindValue(2, $record->title, PDO::PARAM_STR);
        $statement->bindValue(3, $record->body, PDO::PARAM_STR);
        $statement->bindValue(4, $record->footer, $record->footer === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $statement->bindValue(5, $record->type->value, PDO::PARAM_STR);
        self::bindNullableDateTime($statement, 6, $record->publishedAt);
        $statement->bindValue(7, $createdBy, PDO::PARAM_INT);
        $statement->bindValue(8, self::formatUtc($now), PDO::PARAM_STR);
        $statement->bindValue(9, self::formatUtc($now), PDO::PARAM_STR);
        $statement->execute();

        $id = $this->pdo->lastInsertId();
        if ($id === false) {
            throw new RuntimeException('Announcement record did not return an id.');
        }

        return (int) $id;
    }

    public function update(
        int $id,
        string $title,
        string $body,
        AnnouncementType $type,
        ?DateTimeImmutable $publishedAt,
        ?string $footer = null,
    ): bool {
        if ($id < 1) {
            throw new InvalidArgumentException('Announcement id must be positive.');
        }

        $statement = $this->pdo->prepare(
            'UPDATE announcements'
            . ' SET title = ?, body = ?, footer = ?, type = ?, published_at = ?, updated_at = UTC_TIMESTAMP()'
            . ' WHERE id = ?',
        );
        $statement->bindValue(1, self::normaliseTitle($title), PDO::PARAM_STR);
        $statement->bindValue(2, self::normaliseBody($body), PDO::PARAM_STR);
        $footer = trim($footer ?? '');
        $statement->bindValue(3, $footer === '' ? null : $footer, $footer === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $statement->bindValue(4, $type->value, PDO::PARAM_STR);
        self::bindNullableDateTime($statement, 5, $publishedAt);
        $statement->bindValue(6, $id, PDO::PARAM_INT);
        $statement->execute();

        return $statement->rowCount() > 0;
    }

    public function delete(int $id): void
    {
        if ($id < 1) {
            throw new InvalidArgumentException('Announcement id must be positive.');
        }

        $statement = $this->pdo->prepare('DELETE FROM announcements WHERE id = ?');
        $statement->bindValue(1, $id, PDO::PARAM_INT);
        $statement->execute();
    }

    public function findById(int $id): ?AnnouncementRecord
    {
        if ($id < 1) {
            throw new InvalidArgumentException('Announcement id must be positive.');
        }

        $statement = $this->pdo->prepare(
            'SELECT id, slug, title, body, footer, type, published_at, created_by, created_at, updated_at'
            . ' FROM announcements WHERE id = ?',
        );
        $statement->bindValue(1, $id, PDO::PARAM_INT);
        $statement->execute();

        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return PdoAnnouncementRowMapper::fromRow($row);
    }

    public function findBySlug(string $slug): ?AnnouncementRecord
    {
        $statement = $this->pdo->prepare(
            'SELECT id, slug, title, body, footer, type, published_at, created_by, created_at, updated_at'
            . ' FROM announcements WHERE slug = ?',
        );
        $statement->bindValue(1, trim($slug), PDO::PARAM_STR);
        $statement->execute();

        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return PdoAnnouncementRowMapper::fromRow($row);
    }

    public function listPublished(int $limit = 20, int $offset = 0): array
    {
        self::assertValidListing($limit, $offset);

        $statement = $this->pdo->prepare(
            'SELECT id, slug, title, body, footer, type, published_at, created_by, created_at, updated_at'
            . ' FROM announcements'
            . ' WHERE published_at IS NOT NULL AND published_at <= UTC_TIMESTAMP()'
            . ' ORDER BY published_at DESC, id DESC LIMIT ? OFFSET ?',
        );
        $statement->bindValue(1, $limit, PDO::PARAM_INT);
        $statement->bindValue(2, $offset, PDO::PARAM_INT);
        $statement->execute();

        return PdoAnnouncementRowMapper::fromStatement($statement);
    }

    public function listPublishedByType(AnnouncementType $type, int $limit = 20, int $offset = 0): array
    {
        self::assertValidListing($limit, $offset);

        $statement = $this->pdo->prepare(
            'SELECT id, slug, title, body, footer, type, published_at, created_by, created_at, updated_at'
            . ' FROM announcements'
            . ' WHERE type = ? AND published_at IS NOT NULL AND published_at <= UTC_TIMESTAMP()'
            . ' ORDER BY published_at DESC, id DESC LIMIT ? OFFSET ?',
        );
        $statement->bindValue(1, $type->value, PDO::PARAM_STR);
        $statement->bindValue(2, $limit, PDO::PARAM_INT);
        $statement->bindValue(3, $offset, PDO::PARAM_INT);
        $statement->execute();

        return PdoAnnouncementRowMapper::fromStatement($statement);
    }

    public function listAll(int $limit = 20, int $offset = 0, ?AnnouncementType $type = null): array
    {
        self::assertValidListing($limit, $offset);

        $statement = $this->pdo->prepare(
            'SELECT id, slug, title, body, footer, type, published_at, created_by, created_at, updated_at'
            . ' FROM announcements'
            . ($type === null ? '' : ' WHERE type = ?')
            . ' ORDER BY updated_at DESC, id DESC LIMIT ? OFFSET ?',
        );
        $position = 1;
        if ($type !== null) {
            $statement->bindValue($position++, $type->value, PDO::PARAM_STR);
        }

        $statement->bindValue($position++, $limit, PDO::PARAM_INT);
        $statement->bindValue($position, $offset, PDO::PARAM_INT);
        $statement->execute();

        return PdoAnnouncementRowMapper::fromStatement($statement);
    }

    public function countAll(?AnnouncementType $type = null): int
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM announcements' . ($type === null ? '' : ' WHERE type = ?'),
        );
        if ($type !== null) {
            $statement->bindValue(1, $type->value, PDO::PARAM_STR);
        }

        $statement->execute();

        return (int) $statement->fetchColumn();
    }

    private static function assertValidListing(int $limit, int $offset): void
    {
        if ($limit < 1 || $limit > self::MAX_LIST_LIMIT) {
            throw new InvalidArgumentException('Announcement listing limit must be between 1 and 200.');
        }

        if ($offset < 0 || $offset > self::MAX_LIST_OFFSET) {
            throw new InvalidArgumentException('Announcement listing offset must be between 0 and 10000.');
        }
    }

    private static function normaliseTitle(string $title): string
    {
        $trimmed = trim($title);
        $length = mb_strlen($trimmed, 'UTF-8');
        if ($length < 1 || $length > AnnouncementRecord::TITLE_MAX_CODE_POINTS) {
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

    protected static function rowContext(): string
    {
        return 'announcement column';
    }
}
