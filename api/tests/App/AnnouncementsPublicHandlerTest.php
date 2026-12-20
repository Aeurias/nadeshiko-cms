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
use App\Tests\App\Support\AnnouncementsHandlerTestCase;
use App\Tests\App\Support\AnnouncementsFakeAdmins;
use App\Tests\App\Support\AnnouncementsFakeRepository;

final class AnnouncementsPublicHandlerTest extends AnnouncementsHandlerTestCase
{
    public function testPublicListShowsPublishedNewestFirstWithoutSession(): void
    {
        $older = $this->seed('older-news', publishedAt: $this->realNow()->modify('-3 days'));
        $newer = $this->seed('newer-news', publishedAt: $this->realNow()->modify('-1 day'));
        $this->seed('hidden-draft', publishedAt: null);
        $this->seed('scheduled-news', publishedAt: $this->realNow()->modify('+1 day'));

        $response = $this->handler->list($this->getRequest('/announcements'), $this->response());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('announcements/list.twig', $this->lastTemplate);
        $items = $this->lastPageData['announcements'] ?? null;
        self::assertIsArray($items);
        self::assertSame(['newer-news', 'older-news'], array_column($items, 'slug'));
        self::assertSame(
            $newer->publishedAt?->setTimezone(new DateTimeZone('UTC'))->format('j F Y'),
            $items[0]['published_date'] ?? null,
        );
        self::assertSame(
            $older->publishedAt?->setTimezone(new DateTimeZone('UTC'))->format('j F Y'),
            $items[1]['published_date'] ?? null,
        );
    }

    public function testChangelogListsOnlyPublishedChangelogEntries(): void
    {
        $this->seed(
            'xp-tuned',
            title: 'Experience rates tuned',
            body: "Quest experience raised.\nDungeon experience unchanged.",
            publishedAt: $this->realNow()->modify('-1 day'),
            type: AnnouncementType::Changelog,
        );
        $this->seed('news', publishedAt: $this->realNow()->modify('-2 days'));
        $this->seed('draft-notes', publishedAt: null, type: AnnouncementType::Changelog);

        $response = $this->handler->changelog($this->getRequest('/changelog'), $this->response());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('changelog.twig', $this->lastTemplate);
        $entries = $this->lastPageData['entries'] ?? null;
        self::assertIsArray($entries);
        self::assertSame(['xp-tuned'], array_column($entries, 'slug'));
        self::assertSame("Quest experience raised.\nDungeon experience unchanged.", $entries[0]['body'] ?? null);
        self::assertSame(
            'Quest experience raised.<br>Dungeon experience unchanged.',
            $entries[0]['body_html'] ?? null,
        );
    }

    public function testPublicDetailShowsPublishedEntryWithoutSession(): void
    {
        $this->seed('launch-day', body: 'The realm launches today.', publishedAt: $this->realNow()->modify('-2 hours'));

        $response = $this->handler->detail(
            $this->getRequest('/announcements/launch-day'),
            $this->response(),
            'launch-day',
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('announcements/detail.twig', $this->lastTemplate);
        $announcement = $this->lastPageData['announcement'] ?? null;
        self::assertIsArray($announcement);
        self::assertSame('launch-day', $announcement['slug'] ?? null);
        self::assertSame('The realm launches today.', $announcement['body'] ?? null);
    }

    public function testPublicDetailHidesDraftScheduledAndMissingIdentically(): void
    {
        $this->seed('secret-draft', publishedAt: null);
        $this->seed('future-news', publishedAt: $this->realNow()->modify('+1 day'));

        foreach (['secret-draft', 'future-news', 'no-such-slug'] as $slug) {
            $response = $this->handler->detail($this->getRequest('/announcements/' . $slug), $this->response(), $slug);
            self::assertSame(404, $response->getStatusCode(), $slug);
            self::assertSame('{"error":"announcement_not_found"}', (string) $response->getBody(), $slug);
        }
    }
}
