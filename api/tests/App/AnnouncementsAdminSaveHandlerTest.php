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

final class AnnouncementsAdminSaveHandlerTest extends AnnouncementsHandlerTestCase
{
    public function testAdminSaveCreatesPublishedChangelogAndDraft(): void
    {
        $admin = $this->sessionService->create(self::ADMIN_ACCOUNT_ID, 'password');

        $published = $this->handler->adminSave(
            $this->postRequest('/admin/announcements', $this->sessionCookies($admin), $this->signedInBody($admin, [
                'title' => 'Patch notes',
                'slug' => 'patch-notes',
                'type' => 'changelog',
                'published' => '1',
                'body' => 'Fixed the auction house.',
                'footer' => 'Reported by the players.',
            ])),
            $this->response(),
        );
        self::assertSame(303, $published->getStatusCode());
        self::assertSame('/admin/announcements?saved=created', $published->getHeaderLine('Location'));

        $created = $this->announcements->findBySlug('patch-notes');
        self::assertNotNull($created);
        self::assertSame(self::ADMIN_ACCOUNT_ID, $created->createdBy);
        self::assertSame(AnnouncementType::Changelog, $created->type);
        self::assertSame('Reported by the players.', $created->footer);
        self::assertNotNull($created->publishedAt);

        $draft = $this->handler->adminSave(
            $this->postRequest('/admin/announcements', $this->sessionCookies($admin), $this->signedInBody($admin, [
                'title' => 'Quiet draft',
                'slug' => 'quiet-draft',
                'type' => 'announcement',
                'body' => 'Not public yet.',
            ])),
            $this->response(),
        );
        self::assertSame(303, $draft->getStatusCode());
        self::assertSame('/admin/announcements?saved=created', $draft->getHeaderLine('Location'));
        $createdDraft = $this->announcements->findBySlug('quiet-draft');
        self::assertNotNull($createdDraft);
        self::assertNull($createdDraft->publishedAt);
    }

    public function testAdminSaveRejectsInvalidFieldsWithoutStoring(): void
    {
        $admin = $this->sessionService->create(self::ADMIN_ACCOUNT_ID, 'password');
        $valid = [
            'title' => 'Realm news',
            'slug' => 'realm-news',
            'type' => 'announcement',
            'body' => 'Something happened.',
        ];

        $cases = [
            [...$valid, 'slug' => 'Bad Slug!'],
            [...$valid, 'slug' => 'a'],
            [...$valid, 'title' => '   '],
            [...$valid, 'title' => str_repeat('x', 161)],
            [...$valid, 'type' => 'notice'],
            [...$valid, 'body' => '  '],
            [...$valid, 'footer' => str_repeat('x', 201)],
            [...$valid, 'id' => 'abc'],
        ];

        foreach ($cases as $body) {
            $response = $this->handler->adminSave(
                $this->postRequest('/admin/announcements', $this->sessionCookies($admin), $this->signedInBody($admin, $body)),
                $this->response(),
            );
            self::assertSame(400, $response->getStatusCode());
            self::assertStringContainsString('"error":"invalid_announcement"', (string) $response->getBody());
        }

        self::assertSame([], $this->announcements->listAll());
    }

    public function testAdminSaveReportsSlugConflictOnCreate(): void
    {
        $this->seed('taken-slug', publishedAt: null);
        $admin = $this->sessionService->create(self::ADMIN_ACCOUNT_ID, 'password');

        $response = $this->handler->adminSave(
            $this->postRequest('/admin/announcements', $this->sessionCookies($admin), $this->signedInBody($admin, [
                'title' => 'Another entry',
                'slug' => 'taken-slug',
                'type' => 'announcement',
                'body' => 'This slug is already used.',
            ])),
            $this->response(),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"slug_taken"', (string) $response->getBody());
        self::assertCount(1, $this->announcements->listAll());
    }

    public function testAdminSaveUpdatesPreservingSlugAndPublishTimeThenUnpublishes(): void
    {
        $publishedAt = $this->realNow()->modify('-5 days');
        $seeded = $this->seed('realm-news', publishedAt: $publishedAt);
        $admin = $this->sessionService->create(self::ADMIN_ACCOUNT_ID, 'password');

        $response = $this->handler->adminSave(
            $this->postRequest('/admin/announcements', $this->sessionCookies($admin), $this->signedInBody($admin, [
                'id' => (string) $seeded->id,
                'title' => 'Realm news updated',
                'slug' => 'must-not-change',
                'type' => 'changelog',
                'published' => '1',
                'body' => 'Updated body.',
            ])),
            $this->response(),
        );
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/admin/announcements?saved=updated', $response->getHeaderLine('Location'));

        $updated = $this->announcements->findById($seeded->id);
        self::assertNotNull($updated);
        self::assertSame('realm-news', $updated->slug);
        self::assertSame('Realm news updated', $updated->title);
        self::assertSame(AnnouncementType::Changelog, $updated->type);
        self::assertSame(
            $publishedAt->format('Y-m-d H:i:s'),
            $updated->publishedAt?->format('Y-m-d H:i:s'),
        );

        $unpublished = $this->handler->adminSave(
            $this->postRequest('/admin/announcements', $this->sessionCookies($admin), $this->signedInBody($admin, [
                'id' => (string) $seeded->id,
                'title' => 'Realm news updated',
                'slug' => 'realm-news',
                'type' => 'changelog',
                'body' => 'Updated body.',
            ])),
            $this->response(),
        );
        self::assertSame(303, $unpublished->getStatusCode());
        self::assertSame('/admin/announcements?saved=updated', $unpublished->getHeaderLine('Location'));
        self::assertNull($this->announcements->findById($seeded->id)?->publishedAt);
    }

    public function testAdminSaveUnknownIdAnswers404(): void
    {
        $admin = $this->sessionService->create(self::ADMIN_ACCOUNT_ID, 'password');

        $response = $this->handler->adminSave(
            $this->postRequest('/admin/announcements', $this->sessionCookies($admin), $this->signedInBody($admin, [
                'id' => '999',
                'title' => 'Ghost entry',
                'slug' => 'ghost-entry',
                'type' => 'announcement',
                'body' => 'There is no row with this id.',
            ])),
            $this->response(),
        );

        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString('"error":"announcement_not_found"', (string) $response->getBody());
    }

    public function testAdminSaveGateAndCsrfRunBeforeStorage(): void
    {
        $body = [
            'title' => 'Realm news',
            'slug' => 'realm-news',
            'type' => 'announcement',
            'body' => 'Something happened.',
        ];

        $anonymous = $this->handler->adminSave(
            $this->postRequest('/admin/announcements', [], ['_csrf' => 'whatever', ...$body]),
            $this->response(),
        );
        self::assertSame(401, $anonymous->getStatusCode());

        $player = $this->sessionService->create(self::PLAYER_ACCOUNT_ID, 'password');
        $forbidden = $this->handler->adminSave(
            $this->postRequest('/admin/announcements', $this->sessionCookies($player), $this->signedInBody($player, $body)),
            $this->response(),
        );
        self::assertSame(403, $forbidden->getStatusCode());

        $admin = $this->sessionService->create(self::ADMIN_ACCOUNT_ID, 'password');
        $badCsrf = $this->handler->adminSave(
            $this->postRequest('/admin/announcements', $this->sessionCookies($admin), ['_csrf' => 'wrong-token', ...$body]),
            $this->response(),
        );
        self::assertSame(400, $badCsrf->getStatusCode());
        self::assertStringContainsString('"error":"csrf_failed"', (string) $badCsrf->getBody());

        self::assertSame([], $this->announcements->listAll());
    }
}
