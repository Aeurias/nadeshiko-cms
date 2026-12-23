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
use App\App\Http\Support\ArmoryVisibilityGate;
use App\Armory\Armory;
use App\Armory\ArmoryCharacterRepositoryInterface;
use App\Armory\ArmoryDbc;
use App\Characters\BotExclusionService;
use App\Database\ConnectionFactory;
use App\Settings\SiteSettingsService;
use Closure;
use PDO;

/**
 * Builds the armory module: the DBC reader, the game connections and
 * the character page handler.
 */
final class ArmoryWiring
{
    /**
     * @param PDO|Closure(): PDO $world A live handle or a lazy factory; the
     *        equipment lookup is the only consumer, so production passes a
     *        factory and pages that never read the world database never
     *        open the connection.
     * @param Closure(Armory, ArmoryDbc): ArmoryCharacterRepositoryInterface $repositoryFactory
     *        Builds the armory repository; the composition root supplies it so
     *        this layer never names a concrete PDO adapter.
     */
    public static function create(
        AuthPageRenderer $pages,
        PDO $characters,
        PDO|Closure $world,
        Closure $repositoryFactory,
        ?PDO $auth = null,
        ?ProfileSessionResolver $resolver = null,
        ?SiteSettingsService $settings = null,
        ?BotExclusionService $bots = null,
        ?\App\App\Http\HttpSupport $http = null,
        ?ArmoryVisibilityGate $gate = null,
    ): ArmoryCharacterHandler {
        $dbc = new ArmoryDbc(
            dirname(__DIR__, 3) . '/resources/armory/dbc',
            self::cacheDirectory(),
        );
        $realmName = getenv('ARMORY_REALM_NAME');
        $realmId = getenv('ARMORY_REALM_ID');
        $armory = new Armory(
            $dbc,
            $characters,
            $world,
            $realmName === false || $realmName === '' ? 'Campfire' : $realmName,
            $realmId === false || $realmId === '' ? '1' : $realmId,
            $auth,
            '/assets/armory',
            '/assets/armory/icons',
            true,
        );

        return new ArmoryCharacterHandler($armory, $repositoryFactory($armory, $dbc), $dbc, $pages, $resolver, $settings, $bots, $http, $gate);
    }

    private static function cacheDirectory(): ?string
    {
        $directory = getenv('ARMORY_DBC_CACHE_DIR');

        return $directory === false || trim($directory) === '' ? null : trim($directory);
    }
}
