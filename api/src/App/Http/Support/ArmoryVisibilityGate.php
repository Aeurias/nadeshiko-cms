<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http\Support;

use App\App\Http\ProfileSessionResolver;
use App\Settings\SiteSettingsService;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * The one visibility check for the armory, guild and map pages.
 *
 * Each surface reads its own setting (armory.visibility,
 * armory.guild_visibility with fallback to the armory setting, and
 * map.visibility). Only an explicit 'public' opens a surface without
 * a session; anything else, including a missing settings service or
 * a settings read error, fails closed to signed-in.
 */
final class ArmoryVisibilityGate
{
    public function __construct(
        private readonly ?ProfileSessionResolver $resolver = null,
        private readonly ?SiteSettingsService $settings = null,
    ) {
    }

    public function canViewArmory(ServerRequestInterface $request): bool
    {
        return $this->armoryPublic() || $this->signedIn($request);
    }

    public function canViewGuild(ServerRequestInterface $request): bool
    {
        return $this->guildPublic() || $this->signedIn($request);
    }

    public function canViewMap(ServerRequestInterface $request): bool
    {
        return $this->mapPublic() || $this->signedIn($request);
    }

    public function armoryPublic(): bool
    {
        return $this->setting('armory.visibility') === 'public';
    }

    public function guildPublic(): bool
    {
        if ($this->settings === null) {
            return false;
        }

        try {
            return $this->settings->armoryGuildVisibility() === 'public';
        } catch (Throwable) {
            return false;
        }
    }

    public function mapPublic(): bool
    {
        return $this->setting('map.visibility') === 'public';
    }

    /**
     * The Cache-Control value for an armory page: briefly cacheable
     * while public so a hover prefetch is reused; never stored when
     * gated.
     */
    public function cacheControl(): string
    {
        return $this->armoryPublic() ? 'private, max-age=60' : 'private, no-store';
    }

    /**
     * Whether bot characters may be linked from the map: the armory
     * hides them while bots.hide_armory is on, so linking one would
     * land on the armory's not-found response. With the Player bots
     * feature off, bots are shown everywhere including the armory.
     * Fails closed (do not link) when settings are unavailable.
     */
    public function armoryShowsBots(): bool
    {
        if ($this->settings === null) {
            return false;
        }

        try {
            if (!$this->settings->getBool('bots.enabled', true)) {
                return true;
            }

            return !$this->settings->getBool('bots.hide_armory', true);
        } catch (Throwable) {
            return false;
        }
    }

    private function signedIn(ServerRequestInterface $request): bool
    {
        return $this->resolver?->resolve($request) !== null;
    }

    private function setting(string $key): ?string
    {
        if ($this->settings === null) {
            return null;
        }

        try {
            return $this->settings->getPlain($key, 'signed_in');
        } catch (Throwable) {
            return null;
        }
    }
}
