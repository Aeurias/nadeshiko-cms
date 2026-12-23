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
 * Public world map at /map.
 *
 * Reads the online characters once (bots hidden by
 * OnlinePlayerList on the map surface while the Player bots tab
 * hides them there), projects them onto the map sheets and renders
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
        ?ArmoryVisibilityGate $gate = null,
    ) {
        $this->visibilityGate = $gate ?? new ArmoryVisibilityGate($resolver, $settings);
    }

    private readonly ArmoryVisibilityGate $visibilityGate;

    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $response = $response->withHeader('Cache-Control', 'private, no-store');
        if (!$this->isVisible($request)) {
            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        $data = [
            'layers' => [],
            'instances' => [],
            'online_total' => 0,
            'link_characters' => $this->visibilityGate->canViewArmory($request),
        ];

        if ($this->characters !== null && $this->showOnlinePlayers()) {
            try {
                $rows = $this->players->collect(
                    fn (int $limit, int $offset): array => $this->characters->listOnline($limit, $offset),
                    self::ONLINE_LIMIT,
                    'map',
                );
                $markers = $this->markers->build($rows, $data['link_characters']);
                $data['layers'] = $markers['layers'];
                $data['instances'] = $markers['instances'];
                $data['online_total'] = count($rows);
                $data['online_limit'] = self::ONLINE_LIMIT;
            } catch (Throwable) {
            }
        }

        return $this->pages->renderPublicPage($request, $response, 'map.twig', $data);
    }

    private function isVisible(ServerRequestInterface $request): bool
    {
        return $this->visibilityGate->canViewMap($request);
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
