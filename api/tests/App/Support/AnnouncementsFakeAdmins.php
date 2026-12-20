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
 * In-memory admin account flags for handler tests.
 */
final class AnnouncementsFakeAdmins implements AdminAccountRepositoryInterface
{
    /**
     * @var list<int>
     */
    private array $adminIds = [];

    public function isAdmin(int $accountId): bool
    {
        return in_array($accountId, $this->adminIds, true);
    }

    public function grant(int $accountId, ?string $grantedBy, DateTimeImmutable $now): void
    {
        if (!in_array($accountId, $this->adminIds, true)) {
            $this->adminIds[] = $accountId;
        }
    }

    public function revoke(int $accountId): void
    {
        $this->adminIds = array_values(array_filter(
            $this->adminIds,
            static fn (int $id): bool => $id !== $accountId,
        ));
    }

    public function listAdminIds(): array
    {
        return $this->adminIds;
    }
}
