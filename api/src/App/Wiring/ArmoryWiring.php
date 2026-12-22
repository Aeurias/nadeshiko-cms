<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use App\App\Http\ArmoryCharacterHandler;
use App\App\Http\AuthPageRenderer;
use App\App\Http\ProfileSessionResolver;
use App\Armory\Armory;
use App\Armory\ArmoryCharacterQueries;
use App\Armory\ArmoryDbc;
use App\Characters\BotExclusionService;
use App\Database\ConnectionFactory;
use App\Settings\SiteSettingsService;

/**
 * Builds the armory module: the DBC reader, the game connections and
 * the character page handler.
 */
final class ArmoryWiring
{
    public static function create(
        AuthPageRenderer $pages,
        ?ProfileSessionResolver $resolver = null,
        ?SiteSettingsService $settings = null,
        ?BotExclusionService $bots = null,
    ): ?ArmoryCharacterHandler {
        try {
            $characters = ConnectionFactory::createAcoreCharactersConnection();
            $world = ConnectionFactory::createAcoreWorldConnection();
        } catch (\Throwable $error) {
            error_log('nadeshiko-cms: armory unavailable: ' . $error::class);

            return null;
        }

        $dbc = new ArmoryDbc(dirname(__DIR__, 3) . '/resources/armory/dbc');
        $realmName = getenv('ARMORY_REALM_NAME');
        $realmId = getenv('ARMORY_REALM_ID');
        $authDatabase = getenv('DB_ACORE_AUTH_NAME');
        $armory = new Armory(
            $dbc,
            $characters,
            $world,
            $realmName === false || $realmName === '' ? 'Campfire' : $realmName,
            $realmId === false || $realmId === '' ? '1' : $realmId,
            $authDatabase === false || $authDatabase === '' ? 'acore_auth' : $authDatabase,
            '/assets/armory',
            'https://wow.zamimg.com/images/wow/icons',
            true,
        );

        return new ArmoryCharacterHandler($armory, new ArmoryCharacterQueries($armory, $dbc), $dbc, $pages, $resolver, $settings, $bots);
    }
}
