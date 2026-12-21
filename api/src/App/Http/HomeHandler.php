<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Announcements\AnnouncementRecord;
use App\Announcements\AnnouncementRepositoryInterface;
use App\Characters\CharacterRepositoryInterface;
use App\Settings\SettingsFormValues;
use App\Settings\SiteSettingsService;
use DateTimeZone;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * Public realm page at /.
 *
 * Shows the realm status when a status handler is wired (the same
 * cached payload as /status.json, so the page adds no extra probes),
 * the online character list when a character repository is wired and
 * online players are switched on in settings (bots are already
 * excluded by OnlinePlayerList), and the latest announcements as a
 * changelog when an announcement repository is wired. Every lookup is fail-soft: a failure omits
 * only its own data and the landing template still renders with the
 * links to sign in, connect, the armory boards and the tools.
 */
final class HomeHandler
{
    private const int CHANGELOG_LIMIT = 3;

    private const int EXCERPT_MAX_CODE_POINTS = 220;

    public function __construct(
        private readonly AuthPageRenderer $pages,
        private readonly ?StatusHandler $status = null,
        private readonly ?CharacterRepositoryInterface $characters = null,
        private readonly OnlinePlayerList $players = new OnlinePlayerList(),
        private readonly ?AnnouncementRepositoryInterface $announcements = null,
        private readonly ?SiteSettingsService $settings = null,
    ) {
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $data = [];

        if ($this->status !== null) {
            try {
                $data['realm'] = $this->status->realmStatus();
            } catch (Throwable) {
            }
        }

        if ($this->characters !== null && $this->showOnlinePlayers()) {
            try {
                $data['online_players'] = $this->players->collect(
                    fn (int $limit, int $offset): array => $this->characters->listOnline($limit, $offset),
                );
                $data['online_summary'] = OnlinePlayerSummary::summarise($data['online_players']);
                $data['online_limit'] = OnlinePlayerList::ONLINE_LIMIT;
            } catch (Throwable) {
            }
        }

        if ($this->announcements !== null) {
            $data['announcements_enabled'] = $this->announcementsEnabled();
            $display = $this->changelogDisplay();
            $data['changelog_display'] = $display;
            if ($display !== 'hidden') {
                try {
                    $data['announcements'] = $this->changelogEntries(
                        $this->announcements->listPublished(self::CHANGELOG_LIMIT),
                    );
                } catch (Throwable) {
                }
            }
        }

        return $this->pages->renderPublicPage($request, $response, 'home.twig', $data);
    }

    private function announcementsEnabled(): bool
    {
        if ($this->settings === null) {
            return true;
        }

        try {
            return $this->settings->getBool('pages.announcements_enabled', true);
        } catch (Throwable) {
            return true;
        }
    }

    private function changelogDisplay(): string
    {
        if ($this->settings === null) {
            return 'full';
        }

        try {
            $stored = strtolower(trim((string) $this->settings->getPlain('home.changelog_display')));
        } catch (Throwable) {
            return 'full';
        }

        return in_array($stored, SettingsFormValues::HOME_CHANGELOG_MODES, true) ? $stored : 'full';
    }

    private function showOnlinePlayers(): bool
    {
        if ($this->settings === null) {
            return true;
        }

        try {
            return $this->settings->getBool('realm.show_online_count', true);
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * @param list<AnnouncementRecord> $records
     *
     * @return list<array{slug: string, title: string, type: string, published_at: string, published_title: string, excerpt: string}>
     */
    private function changelogEntries(array $records): array
    {
        $entries = [];
        foreach ($records as $record) {
            $published = $record->publishedAt ?? $record->createdAt;
            $entries[] = [
                'slug' => $record->slug,
                'title' => $record->title,
                'type' => $record->type->label(),
                'published_at' => $published->format('j F Y'),
                'published_title' => $published->setTimezone(new DateTimeZone('UTC'))->format('j F Y, H:i') . ' UTC',
                'excerpt' => $this->excerpt($record->body),
            ];
        }

        return $entries;
    }

    private function excerpt(string $body): string
    {
        $plain = trim((string) preg_replace('/\s+/', ' ', strip_tags($body)));
        if (mb_strlen($plain) <= self::EXCERPT_MAX_CODE_POINTS) {
            return $plain;
        }

        return rtrim(mb_substr($plain, 0, self::EXCERPT_MAX_CODE_POINTS)) . '…';
    }
}
