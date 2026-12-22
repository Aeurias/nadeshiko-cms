<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Characters\CharacterRepositoryInterface;
use App\Settings\SiteSettingsService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * Public realm status page at /status.
 *
 * Shows the realm status and the online character list when their
 * services are wired and online players are switched on in settings
 * (bots are already excluded by OnlinePlayerList). Both lookups are
 * fail-soft: a failure omits only its own data and the page still
 * renders. The JSON payload stays at /status.json.
 */
final class StatusPageHandler
{
    public function __construct(
        private readonly AuthPageRenderer $pages,
        private readonly ?StatusHandler $status = null,
        private readonly ?CharacterRepositoryInterface $characters = null,
        private readonly OnlinePlayerList $players = new OnlinePlayerList(),
        private readonly ?SiteSettingsService $settings = null,
        private readonly PlayerMapMarkers $markers = new PlayerMapMarkers(),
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
                if ($this->showStatusMap() && $data['online_players'] !== []) {
                    $data['map'] = $this->markers->build($data['online_players']);
                    $data['link_characters'] = $this->armoryIsPublic();
                }
            } catch (Throwable) {
            }
        }

        return $this->pages->renderPublicPage($request, $response, 'status.twig', $data);
    }

    private function armoryIsPublic(): bool
    {
        if ($this->settings === null) {
            return false;
        }

        try {
            return $this->settings->getPlain('armory.visibility', 'signed_in') === 'public';
        } catch (Throwable) {
            return false;
        }
    }

    private function showStatusMap(): bool
    {
        if ($this->settings === null) {
            return false;
        }

        try {
            // /status is public, so the embedded map only renders when
            // the Live Map itself is open to everyone; a sign-in gated
            // map stays on /map.
            return $this->settings->getBool('map.show_on_status', false)
                && $this->settings->getPlain('map.visibility', 'public') === 'public';
        } catch (Throwable) {
            return false;
        }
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
}
