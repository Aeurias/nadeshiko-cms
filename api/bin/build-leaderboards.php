<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

use App\Characters\BotExclusionService;
use App\Characters\PdoBotExclusionRepository;
use App\Database\ConnectionFactory;
use App\Leaderboard\LeaderboardBuilderService;
use App\Leaderboard\NullStaffAccountRepository;
use App\Leaderboard\PdoLeaderboardRepository;
use App\Leaderboard\PdoStaffAccountRepository;
use App\Settings\PdoSiteSettingsRepository;
use App\Settings\SettingsEncryption;
use App\Settings\SiteSettingsService;

require __DIR__ . '/../vendor/autoload.php';

function buildLeaderboardsUsage(): string
{
    return "Usage: php bin/build-leaderboards.php [--help]\n"
        . "\n"
        . "Rebuild every leaderboard snapshot from acore_characters into wow_cms.\n"
        . "Apply database/017_leaderboard_snapshots.sql to wow_cms first.\n"
        . "Operator bot accounts and acore_auth staff (account_access.gmlevel > 0) are excluded.\n"
        . "Output is the stored entry count per board as JSON.\n"
        . "Failures print a scrubbed error to STDERR.\n";
}

$args = array_slice($argv ?? [], 1);

if (in_array('--help', $args, true)) {
    echo buildLeaderboardsUsage();
    exit(0);
}

if ($args !== []) {
    fwrite(STDERR, buildLeaderboardsUsage());
    exit(2);
}

try {
    $charactersPdo = ConnectionFactory::createAcoreCharactersConnection();
    $cmsPdo = ConnectionFactory::createCmsConnection();
    $settings = new SiteSettingsService(
        new PdoSiteSettingsRepository($cmsPdo),
        new SettingsEncryption(static function (): string {
            $key = getenv('APP_KEY');

            return $key === false ? '' : $key;
        }),
    );
    $bots = new BotExclusionService(new PdoBotExclusionRepository($cmsPdo), $settings);
    $staff = new NullStaffAccountRepository();
    try {
        $staff = new PdoStaffAccountRepository(ConnectionFactory::createAcoreAuthConnection());
    } catch (Throwable $exception) {
        fwrite(
            STDERR,
            'Leaderboard build: staff exclusion skipped (' . $exception::class . ').' . PHP_EOL,
        );
    }

    $builder = new LeaderboardBuilderService(
        $charactersPdo,
        new PdoLeaderboardRepository($cmsPdo),
        $bots,
        $staff,
        static fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC')),
    );

    $counts = $builder->buildAll();

    $json = json_encode($counts);
    if ($json === false) {
        throw new RuntimeException('Could not encode the leaderboard counts.');
    }

    echo $json . PHP_EOL;
} catch (Throwable) {
    fwrite(STDERR, '{"error":"leaderboard_build_failed"}' . PHP_EOL);
    exit(1);
}

exit(0);
