<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\App\Http\Support\ArmoryVisibilityGate;
use App\Characters\CharacterRepositoryInterface;
use App\Settings\SiteSettingsService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * Public realm status page at /status.
 *
 * Shows the realm status and the online character list when their
 * services are wired and online players are switched on in settings.
 * The online list follows the online surface of the Player bots
 * settings, while the embedded Live Map follows the map surface,
 * because the two switches can differ. Both lookups are fail-soft: a
 * failure omits only its own data and the page still renders. The
 * JSON payload stays at /status.json.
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
        ?ArmoryVisibilityGate $gate = null,
    ) {
        $this->visibilityGate = $gate ?? new ArmoryVisibilityGate(null, $settings);
    }

    private readonly ArmoryVisibilityGate $visibilityGate;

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
                if ($this->showStatusMap()) {
                    // The embedded map follows the map surface, which
                    // can differ from the online list's switches.
                    $mapPlayers = $this->players->collectAll(
                        fn (int $limit, int $offset): array => $this->characters->listOnline($limit, $offset),
                        'map',
                    );
                    if ($mapPlayers !== []) {
                        $data['link_characters'] = $this->visibilityGate->armoryPublic();
                        $data['link_bots'] = $this->visibilityGate->armoryShowsBots();
                        $points = $this->markers->points($mapPlayers, $data['link_characters']);
                        $layers = [];
                        foreach ($points['layers'] as $layer) {
                            $layers[] = [
                                'index' => $layer['index'],
                                'name' => $layer['name'],
                                'count' => count($layer['players']),
                            ];
                        }
                        $data['map'] = ['layers' => $layers];
                    }
                }
            } catch (Throwable) {
            }
        }

        return $this->pages->renderPublicPage($request, $response, 'status.twig', $data);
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
                && $this->settings->getPlain('map.visibility', 'signed_in') === 'public';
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
