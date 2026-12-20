<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

use App\Characters\BotBootstrapService;
use App\Characters\PdoBotExclusionRepository;
use App\Database\ConnectionFactory;

require __DIR__ . '/../vendor/autoload.php';

function seedBotExclusionsUsage(): string
{
    return "Usage: php bin/seed-bot-exclusions.php [--dry-run | --confirm] [--playerbots=PATH] [--added-by=NAME]\n"
        . "\n"
        . "Copy operator-confirmed bot identities into the CMS bot exclusion lists.\n"
        . "With neither --dry-run nor --confirm, the command only previews counts.\n"
        . "Use --confirm to write. --dry-run and --confirm cannot be used together.\n"
        . "--playerbots=PATH reads one operator-confirmed playerbot account id per line.\n"
        . "--added-by=NAME records who ran the bootstrap (trimmed, capped at 64 characters).\n"
        . "Output is counts as JSON. Failures print a scrubbed error to STDERR.\n";
}

$args = array_slice($argv ?? [], 1);

if (in_array('--help', $args, true)) {
    echo seedBotExclusionsUsage();
    exit(0);
}

$dryRun = false;
$confirm = false;
$playerbotsPath = null;
$addedBy = null;

foreach ($args as $arg) {
    if ($arg === '--dry-run') {
        $dryRun = true;
    } elseif ($arg === '--confirm') {
        $confirm = true;
    } elseif (str_starts_with($arg, '--playerbots=')) {
        $value = substr($arg, strlen('--playerbots='));
        if ($value === '') {
            fwrite(STDERR, seedBotExclusionsUsage());
            exit(2);
        }

        $playerbotsPath = $value;
    } elseif (str_starts_with($arg, '--added-by=')) {
        $value = substr($arg, strlen('--added-by='));
        if ($value === '') {
            fwrite(STDERR, seedBotExclusionsUsage());
            exit(2);
        }

        $addedBy = $value;
    } else {
        fwrite(STDERR, seedBotExclusionsUsage());
        exit(2);
    }
}

if ($dryRun && $confirm) {
    fwrite(STDERR, seedBotExclusionsUsage());
    exit(2);
}

try {
    $charactersPdo = ConnectionFactory::createAcoreCharactersConnection();
    $cmsPdo = ConnectionFactory::createCmsConnection();
    $service = new BotBootstrapService(
        $charactersPdo,
        new PdoBotExclusionRepository($cmsPdo),
        ConnectionFactory::createAcoreAuthConnection(),
    );

    $counts = $confirm
        ? $service->apply($playerbotsPath, $addedBy)
        : $service->preview($playerbotsPath);

    $json = json_encode($counts);
    if ($json === false) {
        throw new RuntimeException('Could not encode the bootstrap counts.');
    }

    echo $json . PHP_EOL;
} catch (Throwable) {
    fwrite(STDERR, '{"error":"bootstrap_failed"}' . PHP_EOL);
    exit(1);
}

exit(0);
