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

final class AnnouncementsAdminShowHandlerTest extends AnnouncementsHandlerTestCase
{
    public function testAdminShowGatesAndPassesSessionCsrfToken(): void
    {
        $this->seed('listed-draft', publishedAt: null);

        $anonymous = $this->handler->adminShow($this->getRequest('/admin/announcements'), $this->response());
        self::assertSame(401, $anonymous->getStatusCode());
        self::assertStringContainsString('"error":"authentication_required"', (string) $anonymous->getBody());

        $player = $this->sessionService->create(self::PLAYER_ACCOUNT_ID, 'password');
        $forbidden = $this->handler->adminShow(
            $this->getRequest('/admin/announcements', $this->sessionCookies($player)),
            $this->response(),
        );
        self::assertSame(403, $forbidden->getStatusCode());
        self::assertStringContainsString('"error":"forbidden"', (string) $forbidden->getBody());

        $admin = $this->sessionService->create(self::ADMIN_ACCOUNT_ID, 'password');
        $response = $this->handler->adminShow(
            $this->getRequest('/admin/announcements', $this->sessionCookies($admin)),
            $this->response(),
        );
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('admin/announcements.twig', $this->lastTemplate);
        self::assertSame($admin->rawCsrfToken, $this->lastPageData['csrf_token'] ?? null);
        $items = $this->lastPageData['announcements'] ?? null;
        self::assertIsArray($items);
        self::assertSame(['listed-draft'], array_column($items, 'slug'));
        self::assertSame('Draft', $items[0]['status_label'] ?? null);
        self::assertFalse($items[0]['published'] ?? true);
    }

    public function testAdminShowPassesSavedFlashForRedirectedActions(): void
    {
        $admin = $this->sessionService->create(self::ADMIN_ACCOUNT_ID, 'password');

        $cases = [
            'created' => 'Entry created.',
            'updated' => 'Entry saved.',
            'deleted' => 'Entry deleted.',
        ];

        foreach ($cases as $saved => $expectedFlash) {
            $response = $this->handler->adminShow(
                $this->getRequest('/admin/announcements', $this->sessionCookies($admin))
                    ->withQueryParams(['saved' => $saved]),
                $this->response(),
            );

            self::assertSame(200, $response->getStatusCode(), $saved);
            self::assertSame($expectedFlash, $this->lastPageData['flash'] ?? null, $saved);
        }

        $this->handler->adminShow(
            $this->getRequest('/admin/announcements', $this->sessionCookies($admin))
                ->withQueryParams(['saved' => 'unknown']),
            $this->response(),
        );
        self::assertArrayNotHasKey('flash', $this->lastPageData);
    }

    public function testAdminShowRejectsAnInvalidOffset(): void
    {
        $admin = $this->sessionService->create(self::ADMIN_ACCOUNT_ID, 'password');

        foreach (['-1', 'abc', '1.5', '', '10001'] as $invalid) {
            $response = $this->handler->adminShow(
                $this->getRequest('/admin/announcements', $this->sessionCookies($admin))
                    ->withQueryParams(['offset' => $invalid]),
                $this->response(),
            );

            self::assertSame(400, $response->getStatusCode(), $invalid);
            self::assertStringContainsString('"error":"invalid_offset"', (string) $response->getBody(), $invalid);
        }
    }

    public function testAdminShowListsTheRequestedOffsetPage(): void
    {
        for ($index = 1; $index <= 25; $index++) {
            $this->seed('news-' . $index);
        }

        $admin = $this->sessionService->create(self::ADMIN_ACCOUNT_ID, 'password');
        $response = $this->handler->adminShow(
            $this->getRequest('/admin/announcements', $this->sessionCookies($admin))
                ->withQueryParams(['offset' => '20']),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(20, $this->lastPageData['offset'] ?? null);
        self::assertArrayHasKey('previous_offset', $this->lastPageData);
        self::assertSame(0, $this->lastPageData['previous_offset']);
        self::assertArrayHasKey('next_offset', $this->lastPageData);
        self::assertNull($this->lastPageData['next_offset']);
        self::assertSame(
            ['news-5', 'news-4', 'news-3', 'news-2', 'news-1'],
            array_column($this->lastPageData['announcements'] ?? [], 'slug'),
        );
    }

    public function testAdminShowOffersTheNextPageWhenMoreRemain(): void
    {
        for ($index = 1; $index <= 21; $index++) {
            $this->seed('news-' . $index);
        }

        $admin = $this->sessionService->create(self::ADMIN_ACCOUNT_ID, 'password');
        $response = $this->handler->adminShow(
            $this->getRequest('/admin/announcements', $this->sessionCookies($admin)),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(0, $this->lastPageData['offset'] ?? null);
        self::assertArrayHasKey('previous_offset', $this->lastPageData);
        self::assertNull($this->lastPageData['previous_offset']);
        self::assertSame(20, $this->lastPageData['next_offset'] ?? null);
        self::assertCount(20, $this->lastPageData['announcements'] ?? []);
    }

    public function testAdminShowNamesThePublishingAccountAndFiltersByType(): void
    {
        $this->seed('older-news', publishedAt: $this->now->modify('-2 days'), type: AnnouncementType::Announcement);
        $this->seed('rates-raised', publishedAt: $this->now->modify('-1 hour'), type: AnnouncementType::Changelog);

        $admin = $this->sessionService->create(self::ADMIN_ACCOUNT_ID, 'password');
        $response = $this->handler->adminShow(
            $this->getRequest('/admin/announcements', $this->sessionCookies($admin))
                ->withQueryParams(['type' => 'changelog']),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        $items = $this->lastPageData['announcements'] ?? [];
        self::assertSame(['rates-raised'], array_column($items, 'slug'));
        self::assertSame('cmsadmin', $items[0]['author'] ?? null);
        self::assertSame('16 December 2026, 11:00 UTC', $items[0]['published_time'] ?? null);
        self::assertSame('changelog', $this->lastPageData['type_filter'] ?? null);
        self::assertSame(1, $this->lastPageData['page_count'] ?? null);
    }
}
