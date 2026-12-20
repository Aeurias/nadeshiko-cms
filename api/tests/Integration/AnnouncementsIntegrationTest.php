<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Announcements\AnnouncementRecord;
use App\Announcements\AnnouncementType;
use App\Announcements\PdoAnnouncementRepository;
use App\Database\ConnectionFactory;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Live proof for the announcements repository in wow_cms.
 *
 * Skipped unless RUN_DB_INTEGRATION=1. Connects through
 * ConnectionFactory to the local wow_cms database, applies
 * database/015_announcements.sql twice (the second run proves
 * the IF NOT EXISTS guard), then creates, reads, updates and
 * deletes its own three slugs only, cleaning them up in a
 * finally block. No acore_auth row is touched; created_by
 * uses a fake high account id.
 */
final class AnnouncementsIntegrationTest extends TestCase
{
    private const string SLUG_PUBLISHED = 'integration-announcement-published';

    private const string SLUG_DRAFT = 'integration-announcement-draft';

    private const string SLUG_SCHEDULED = 'integration-announcement-scheduled';

    private const int CREATED_BY = 2_147_483_001;

    private ?PDO $cmsPdo = null;

    public function testAnnouncementCrudAndPublishedFiltering(): void
    {
        if (getenv('RUN_DB_INTEGRATION') !== '1') {
            self::markTestSkipped('Set RUN_DB_INTEGRATION=1 to run the database integration test.');
        }

        $this->applyLocalTestDatabaseDefaults();

        $this->cmsPdo = ConnectionFactory::createCmsConnection();
        $this->applyAnnouncementsSchema($this->cmsPdo);

        $repository = new PdoAnnouncementRepository($this->cmsPdo);
        $now = self::nowUtcTruncatedToSeconds();
        $publishedAt = $now->modify('-86400 seconds');
        $scheduledAt = $now->modify('+86400 seconds');

        try {
            $this->cleanupRows();

            self::assertNull($repository->findBySlug(self::SLUG_PUBLISHED));

            $publishedId = $repository->create(
                self::SLUG_PUBLISHED,
                'Integration announcement',
                "First line.\nSecond line.",
                AnnouncementType::Announcement,
                $publishedAt,
                self::CREATED_BY,
                $now,
                'Maintained by the realm team.',
            );
            $draftId = $repository->create(
                self::SLUG_DRAFT,
                'Integration draft',
                'Draft body.',
                AnnouncementType::Changelog,
                null,
                self::CREATED_BY,
                $now,
            );
            $scheduledId = $repository->create(
                self::SLUG_SCHEDULED,
                'Integration scheduled',
                'Scheduled body.',
                AnnouncementType::Announcement,
                $scheduledAt,
                self::CREATED_BY,
                $now,
            );

            $stored = $repository->findById($publishedId);
            self::assertNotNull($stored);
            self::assertSame(self::SLUG_PUBLISHED, $stored->slug);
            self::assertSame('Integration announcement', $stored->title);
            self::assertSame("First line.\nSecond line.", $stored->body);
            self::assertSame('Maintained by the realm team.', $stored->footer);
            self::assertSame(AnnouncementType::Announcement, $stored->type);
            self::assertSame($publishedAt->format('Y-m-d H:i:s'), $stored->publishedAt?->format('Y-m-d H:i:s'));
            self::assertSame(self::CREATED_BY, $stored->createdBy);
            self::assertSame($now->format('Y-m-d H:i:s'), $stored->createdAt->format('Y-m-d H:i:s'));

            $draft = $repository->findBySlug(self::SLUG_DRAFT);
            self::assertNotNull($draft);
            self::assertSame($draftId, $draft->id);
            self::assertSame(AnnouncementType::Changelog, $draft->type);
            self::assertNull($draft->publishedAt);

            $publishedSlugs = array_map(
                static fn (AnnouncementRecord $record): string => $record->slug,
                $repository->listPublished(20, 0),
            );
            self::assertContains(self::SLUG_PUBLISHED, $publishedSlugs);
            self::assertNotContains(self::SLUG_DRAFT, $publishedSlugs);
            self::assertNotContains(self::SLUG_SCHEDULED, $publishedSlugs);

            $allSlugs = array_map(
                static fn (AnnouncementRecord $record): string => $record->slug,
                $repository->listAll(20, 0),
            );
            self::assertContains(self::SLUG_PUBLISHED, $allSlugs);
            self::assertContains(self::SLUG_DRAFT, $allSlugs);
            self::assertContains(self::SLUG_SCHEDULED, $allSlugs);

            self::assertTrue($repository->update(
                $publishedId,
                'Integration announcement revised',
                'Revised body.',
                AnnouncementType::Changelog,
                null,
            ));
            $revised = $repository->findById($publishedId);
            self::assertNotNull($revised);
            self::assertSame(self::SLUG_PUBLISHED, $revised->slug);
            self::assertSame('Integration announcement revised', $revised->title);
            self::assertSame('Revised body.', $revised->body);
            self::assertSame(AnnouncementType::Changelog, $revised->type);
            self::assertNull($revised->publishedAt);
            self::assertGreaterThanOrEqual(
                $stored->updatedAt->format('Y-m-d H:i:s'),
                $revised->updatedAt->format('Y-m-d H:i:s'),
            );

            self::assertFalse($repository->update(
                2_147_483_647,
                'Missing announcement',
                'No row has this id.',
                AnnouncementType::Announcement,
                null,
            ));

            try {
                $repository->create(
                    self::SLUG_PUBLISHED,
                    'Duplicate slug',
                    'The unique key must refuse this.',
                    AnnouncementType::Announcement,
                    null,
                    self::CREATED_BY,
                    $now,
                );
                self::fail('Creating a duplicate slug must fail.');
            } catch (PDOException $exception) {
                self::assertSame('23000', $exception->errorInfo[0] ?? null);
            }

            $invalidLimitThrown = false;
            try {
                $repository->listPublished(0, 0);
            } catch (InvalidArgumentException) {
                $invalidLimitThrown = true;
            }
            self::assertTrue($invalidLimitThrown, 'A zero listing limit must fail.');

            $repository->delete($draftId);
            self::assertNull($repository->findById($draftId));
            $repository->delete($draftId);
            self::assertNotNull($repository->findById($scheduledId));
        } finally {
            $this->cleanupRows();
        }
    }

    /**
     * Fill unset DB_CMS_* variables with the local test stack values,
     * mirroring AdminAccountsIntegrationTest. Host and credentials
     * only fill variables that are unset or empty, so explicit CI
     * values still win. The database name is pinned to wow_cms.
     */
    private function applyLocalTestDatabaseDefaults(): void
    {
        $defaults = [
            'DB_CMS_HOST' => 'db',
            'DB_CMS_PORT' => '3306',
            'DB_CMS_USER' => 'wow_cms_dev',
            'DB_CMS_PASS' => 'dev-only-change-me',
        ];

        foreach ($defaults as $name => $value) {
            $current = getenv($name);
            if ($current === false || $current === '') {
                putenv($name . '=' . $value);
                $_ENV[$name] = $value;
                $_SERVER[$name] = $value;
            }
        }

        putenv('DB_CMS_NAME=wow_cms');
        $_ENV['DB_CMS_NAME'] = 'wow_cms';
        $_SERVER['DB_CMS_NAME'] = 'wow_cms';
    }

    private function applyAnnouncementsSchema(PDO $cmsPdo): void
    {
        $schemaPath = dirname(__DIR__, 2) . '/database/015_announcements.sql';
        $schema = file_get_contents($schemaPath);
        if ($schema === false) {
            self::fail('Could not read the announcements schema at ' . $schemaPath . '.');
        }

        // 015 runs twice on purpose: the second run must be a
        // no-op, proving its IF NOT EXISTS guard is idempotent.
        foreach ([1, 2] as $attempt) {
            $executed = $cmsPdo->exec($schema);
            self::assertNotFalse($executed, 'Applying database/015_announcements.sql failed.');
        }
    }

    private function cleanupRows(): void
    {
        if ($this->cmsPdo === null) {
            return;
        }

        foreach ([self::SLUG_PUBLISHED, self::SLUG_DRAFT, self::SLUG_SCHEDULED] as $slug) {
            try {
                $statement = $this->cmsPdo->prepare(
                    'DELETE FROM announcements WHERE slug = ?',
                );
                $statement->bindValue(1, $slug, PDO::PARAM_STR);
                $statement->execute();
            } catch (Throwable) {
                // A failed cleanup must not mask the real test result.
            }
        }
    }

    private static function nowUtcTruncatedToSeconds(): DateTimeImmutable
    {
        $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        return new DateTimeImmutable($now, new DateTimeZone('UTC'));
    }
}
