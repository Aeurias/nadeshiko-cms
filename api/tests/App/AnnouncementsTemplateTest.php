<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\Announcements\AnnouncementBodyFormatter;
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

final class AnnouncementsTemplateTest extends AnnouncementsHandlerTestCase
{
    public function testTemplatesRenderAndEscapeAnnouncementContent(): void
    {
        $view = Twig::create($this->templatesPath(), [
            'cache' => false,
            'autoescape' => 'html',
        ]);

        $detail = $view->render($this->response(), 'announcements/detail.twig', [
            'announcement' => [
                'title' => '<script>alert("xss")</script>',
                'type_label' => 'Announcement',
                'published_date' => '3 September 2026',
                'body' => 'Line one <b>bold</b>',
                'body_html' => AnnouncementBodyFormatter::toHtml('Line one <b>bold</b> **loud**'),
            ],
        ]);
        $detailBody = (string) $detail->getBody();
        self::assertStringContainsString('&lt;script&gt;', $detailBody);
        self::assertStringNotContainsString('<script>alert', $detailBody);
        self::assertStringContainsString('&lt;b&gt;bold&lt;/b&gt;', $detailBody);
        self::assertStringContainsString('<strong>loud</strong>', $detailBody);
        self::assertStringContainsString('href="/announcements"', $detailBody);

        $adminBody = (string) $view->render($this->response(), 'admin/announcements.twig', [
            'csrf_token' => 'csrf-value',
            'announcements' => [
                [
                    'id' => 5,
                    'slug' => 'realm-news',
                    'title' => 'Realm news',
                    'body' => 'Body text',
                    'type' => 'changelog',
                    'type_label' => 'Changelog',
                    'published' => true,
                    'published_date' => '3 September 2026',
                    'status_label' => 'Published',
                ],
            ],
        ])->getBody();
        self::assertStringContainsString('action="/admin/announcements"', $adminBody);
        self::assertStringContainsString('action="/admin/announcements/delete"', $adminBody);
        self::assertStringContainsString('name="_csrf" value="csrf-value"', $adminBody);
        self::assertStringContainsString('<option value="changelog" selected>Patch note (changelog)</option>', $adminBody);
        self::assertStringContainsString('checked', $adminBody);

        $changelogBody = (string) $view->render($this->response(), 'changelog.twig', [
            'entries' => [
                [
                    'title' => 'Meow',
                    'slug' => 'meow',
                    'published_date' => '20 December 2026',
                    'body' => 'o_o',
                ],
            ],
        ])->getBody();
        self::assertStringContainsString('<h2 class="cms-changelog__entry-title" id="changelog-entry-1">Meow</h2>', $changelogBody);
        self::assertStringNotContainsString('href="/announcements/', $changelogBody);
    }
}
