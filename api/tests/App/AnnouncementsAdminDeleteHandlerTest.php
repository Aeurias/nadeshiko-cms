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

final class AnnouncementsAdminDeleteHandlerTest extends AnnouncementsHandlerTestCase
{
    public function testAdminDeleteIsGatedCsrfCheckedAndIdempotent(): void
    {
        $seeded = $this->seed('delete-me', publishedAt: null);
        $admin = $this->sessionService->create(self::ADMIN_ACCOUNT_ID, 'password');
        $player = $this->sessionService->create(self::PLAYER_ACCOUNT_ID, 'password');

        $forbidden = $this->handler->adminDelete(
            $this->postRequest('/admin/announcements/delete', $this->sessionCookies($player), $this->signedInBody($player, [
                'id' => (string) $seeded->id,
            ])),
            $this->response(),
        );
        self::assertSame(403, $forbidden->getStatusCode());

        $badCsrf = $this->handler->adminDelete(
            $this->postRequest('/admin/announcements/delete', $this->sessionCookies($admin), [
                '_csrf' => 'wrong-token',
                'id' => (string) $seeded->id,
            ]),
            $this->response(),
        );
        self::assertSame(400, $badCsrf->getStatusCode());
        self::assertNotNull($this->announcements->findById($seeded->id));

        $deleted = $this->handler->adminDelete(
            $this->postRequest('/admin/announcements/delete', $this->sessionCookies($admin), $this->signedInBody($admin, [
                'id' => (string) $seeded->id,
            ])),
            $this->response(),
        );
        self::assertSame(303, $deleted->getStatusCode());
        self::assertSame('/admin/announcements?saved=deleted', $deleted->getHeaderLine('Location'));
        self::assertNull($this->announcements->findById($seeded->id));

        $again = $this->handler->adminDelete(
            $this->postRequest('/admin/announcements/delete', $this->sessionCookies($admin), $this->signedInBody($admin, [
                'id' => (string) $seeded->id,
            ])),
            $this->response(),
        );
        self::assertSame(303, $again->getStatusCode());
        self::assertSame('/admin/announcements?saved=deleted', $again->getHeaderLine('Location'));
    }
}
