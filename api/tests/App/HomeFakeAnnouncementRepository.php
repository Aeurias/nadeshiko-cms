<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\Announcements\AnnouncementRecord;
use App\Announcements\AnnouncementRepositoryInterface;
use App\Announcements\AnnouncementType;
use DateTimeImmutable;
use RuntimeException;

final class HomeFakeAnnouncementRepository implements AnnouncementRepositoryInterface
{
    /**
     * @var list<AnnouncementRecord>
     */
    public array $published = [];

    public bool $fail = false;

    public int $lastLimit = 0;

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
        throw new RuntimeException('Not used by the home page tests.');
    }

    public function update(
        int $id,
        string $title,
        string $body,
        AnnouncementType $type,
        ?DateTimeImmutable $publishedAt,
        ?string $footer = null,
    ): bool {
        throw new RuntimeException('Not used by the home page tests.');
    }

    public function delete(int $id): void
    {
        throw new RuntimeException('Not used by the home page tests.');
    }

    public function findById(int $id): ?AnnouncementRecord
    {
        throw new RuntimeException('Not used by the home page tests.');
    }

    public function findBySlug(string $slug): ?AnnouncementRecord
    {
        throw new RuntimeException('Not used by the home page tests.');
    }

    /**
     * @return list<AnnouncementRecord>
     */
    public function listPublished(int $limit = 20, int $offset = 0): array
    {
        if ($this->fail) {
            throw new RuntimeException('The announcement database is unavailable.');
        }

        $this->lastLimit = $limit;

        return $this->published;
    }

    /**
     * @return list<AnnouncementRecord>
     */
    public function listPublishedByType(AnnouncementType $type, int $limit = 20, int $offset = 0): array
    {
        throw new RuntimeException('Not used by the home page tests.');
    }

    /**
     * @return list<AnnouncementRecord>
     */
    public function listAll(int $limit = 20, int $offset = 0, ?AnnouncementType $type = null): array
    {
        throw new RuntimeException('Not used by the home page tests.');
    }

    public function countAll(?AnnouncementType $type = null): int
    {
        throw new RuntimeException('Not used by the home page tests.');
    }
}
