<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Announcements;

use App\Database\PdoValueMapping;
use PDO;
use PDOStatement;

/**
 * Maps announcement result rows to records.
 *
 * Datetimes arrive as UTC 'Y-m-d H:i:s' strings from the DATETIME
 * columns in database/015_announcements.sql, so the shared
 * PdoValueMapping helpers parse them in UTC. The row context keeps
 * an unexpected column value named after the announcement table.
 */
final class PdoAnnouncementRowMapper
{
    use PdoValueMapping;

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): AnnouncementRecord
    {
        $publishedAt = self::rowNullableString($row, 'published_at');
        $footer = self::rowNullableString($row, 'footer');

        return new AnnouncementRecord(
            id: self::rowInt($row, 'id'),
            slug: self::rowString($row, 'slug'),
            title: self::rowString($row, 'title'),
            body: self::rowString($row, 'body'),
            type: AnnouncementType::from(self::rowString($row, 'type')),
            publishedAt: $publishedAt === null ? null : self::parseUtc($publishedAt),
            createdBy: self::rowInt($row, 'created_by'),
            createdAt: self::parseUtc(self::rowString($row, 'created_at')),
            updatedAt: self::parseUtc(self::rowString($row, 'updated_at')),
            footer: $footer,
        );
    }

    /**
     * @return list<AnnouncementRecord>
     */
    public static function fromStatement(PDOStatement $statement): array
    {
        $records = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $records[] = self::fromRow($row);
        }

        return $records;
    }

    protected static function rowContext(): string
    {
        return 'announcement column';
    }
}
