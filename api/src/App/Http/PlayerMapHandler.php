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
 * Public world map at /map.
 *
 * Reads the online characters once (bots already excluded by
 * OnlinePlayerList), projects them onto the map sheets and renders
 * one layer per continent plus a list of instance players. The lookup
 * is fail-soft and the page waits for the same online-players setting
 * as / and /status.
 */
final class PlayerMapHandler
{
    /** The repository caps a single online query at 200 rows. */
    private const int ONLINE_LIMIT = 200;

    public function __construct(
        private readonly AuthPageRenderer $pages,
        private readonly ?CharacterRepositoryInterface $characters = null,
        private readonly OnlinePlayerList $players = new OnlinePlayerList(),
        private readonly ?SiteSettingsService $settings = null,
        private readonly PlayerMapMarkers $markers = new PlayerMapMarkers(),
        private readonly ?ProfileSessionResolver $resolver = null,
    ) {
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        if (!$this->isVisible($request)) {
            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        $data = ['layers' => [], 'instances' => [], 'online_total' => 0];

        if ($this->characters !== null && $this->showOnlinePlayers()) {
            try {
                $rows = $this->players->players($this->characters->listOnline(self::ONLINE_LIMIT));
                $data = $this->markers->build($rows) + ['online_total' => count($rows)];
                $data['online_limit'] = self::ONLINE_LIMIT;
            } catch (Throwable) {
            }
        }

        return $this->pages->renderPublicPage($request, $response, 'map.twig', $data);
    }

    private function isVisible(ServerRequestInterface $request): bool
    {
        return $this->visibility() === 'public'
            || $this->resolver?->resolve($request) !== null;
    }

    private function visibility(): string
    {
        if ($this->settings === null) {
            return 'public';
        }

        try {
            return $this->settings->getPlain('map.visibility', 'public') === 'signed_in' ? 'signed_in' : 'public';
        } catch (Throwable) {
            return 'public';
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
