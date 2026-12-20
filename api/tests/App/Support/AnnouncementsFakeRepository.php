<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App\Support;

use App\Announcements\AnnouncementRecord;
use App\Announcements\AnnouncementRepositoryInterface;
use App\Announcements\AnnouncementType;
use App\App\Http\AnnouncementsHandler;
use App\App\Http\AuthPageRenderer;
use App\App\Http\FailClosedTurnstileVerifier;
use App\App\Http\HttpSupport;
use App\App\Http\ProfileSessionResolver;
use App\Auth\AdminAccountRepositoryInterface;
use App\Auth\TokenService;
use App\Session\CreatedSession;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Tests\Auth\InMemorySessionRepository;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;

/**
 * In-memory announcement storage for handler tests.
 */
final class AnnouncementsFakeRepository implements AnnouncementRepositoryInterface
{
    /**
     * @var array<int, AnnouncementRecord>
     */
    private array $records = [];

    private int $nextId = 1;

    public function seed(
        string $slug,
        string $title = 'Realm news',
        string $body = 'Something happened in the realm.',
        ?DateTimeImmutable $publishedAt = null,
        AnnouncementType $type = AnnouncementType::Announcement,
        ?string $footer = null,
    ): AnnouncementRecord {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $record = new AnnouncementRecord(
            id: $this->nextId,
            slug: $slug,
            title: $title,
            body: $body,
            type: $type,
            publishedAt: $publishedAt,
            createdBy: 7,
            createdAt: $now,
            updatedAt: $now,
            footer: $footer,
        );
        $this->records[$this->nextId] = $record;
        $this->nextId++;

        return $record;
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
        if ($this->findBySlug($slug) !== null) {
            throw new InvalidArgumentException('Announcement slug is already taken.');
        }

        $record = new AnnouncementRecord(
            id: $this->nextId,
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
        $this->records[$this->nextId] = $record;
        $this->nextId++;

        return $record->id;
    }

    public function update(
        int $id,
        string $title,
        string $body,
        AnnouncementType $type,
        ?DateTimeImmutable $publishedAt,
        ?string $footer = null,
    ): bool {
        $existing = $this->records[$id] ?? null;
        if ($existing === null) {
            return false;
        }

        $this->records[$id] = new AnnouncementRecord(
            id: $existing->id,
            slug: $existing->slug,
            title: $title,
            body: $body,
            type: $type,
            publishedAt: $publishedAt,
            createdBy: $existing->createdBy,
            createdAt: $existing->createdAt,
            updatedAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
            footer: $footer,
        );

        return true;
    }

    public function delete(int $id): void
    {
        unset($this->records[$id]);
    }

    public function findById(int $id): ?AnnouncementRecord
    {
        return $this->records[$id] ?? null;
    }

    public function findBySlug(string $slug): ?AnnouncementRecord
    {
        foreach ($this->records as $record) {
            if ($record->slug === trim($slug)) {
                return $record;
            }
        }

        return null;
    }

    public function listPublished(int $limit = 20, int $offset = 0): array
    {
        self::assertValidListing($limit, $offset);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $published = array_values(array_filter(
            $this->records,
            static fn (AnnouncementRecord $record): bool => $record->publishedAt !== null && $record->publishedAt <= $now,
        ));
        usort(
            $published,
            static function (AnnouncementRecord $left, AnnouncementRecord $right): int {
                $byDate = ($right->publishedAt?->getTimestamp() ?? 0) <=> ($left->publishedAt?->getTimestamp() ?? 0);

                return $byDate !== 0 ? $byDate : ($right->id <=> $left->id);
            },
        );

        return array_slice($published, $offset, $limit);
    }

    public function listPublishedByType(AnnouncementType $type, int $limit = 20, int $offset = 0): array
    {
        self::assertValidListing($limit, $offset);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $published = array_values(array_filter(
            $this->records,
            static fn (AnnouncementRecord $record): bool => $record->type === $type
                && $record->publishedAt !== null
                && $record->publishedAt <= $now,
        ));
        usort(
            $published,
            static function (AnnouncementRecord $left, AnnouncementRecord $right): int {
                $byDate = ($right->publishedAt?->getTimestamp() ?? 0) <=> ($left->publishedAt?->getTimestamp() ?? 0);

                return $byDate !== 0 ? $byDate : ($right->id <=> $left->id);
            },
        );

        return array_slice($published, $offset, $limit);
    }

    public function listAll(int $limit = 20, int $offset = 0, ?AnnouncementType $type = null): array
    {
        self::assertValidListing($limit, $offset);
        $records = array_values(array_filter(
            $this->records,
            static fn (AnnouncementRecord $record): bool => $type === null || $record->type === $type,
        ));
        usort(
            $records,
            static function (AnnouncementRecord $left, AnnouncementRecord $right): int {
                $byDate = $right->updatedAt->getTimestamp() <=> $left->updatedAt->getTimestamp();

                return $byDate !== 0 ? $byDate : ($right->id <=> $left->id);
            },
        );

        return array_slice($records, $offset, $limit);
    }

    public function countAll(?AnnouncementType $type = null): int
    {
        return count(array_filter(
            $this->records,
            static fn (AnnouncementRecord $record): bool => $type === null || $record->type === $type,
        ));
    }

    private static function assertValidListing(int $limit, int $offset): void
    {
        if ($limit < 1 || $limit > 200) {
            throw new InvalidArgumentException('Announcement listing limit must be between 1 and 200.');
        }

        if ($offset < 0 || $offset > 10000) {
            throw new InvalidArgumentException('Announcement listing offset must be between 0 and 10000.');
        }
    }
}
