<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

use App\App\Console\PurgeExpiredService;
use App\Auth\Passkey\PdoPasskeyChallengeRepository;
use App\Auth\PdoSecurityEventRepository;
use App\Auth\PdoTokenRepository;
use App\Auth\PdoWebsiteBanRepository;
use App\Database\ConnectionFactory;
use App\RateLimit\PdoRateLimiter;
use App\Session\PdoSessionRepository;
use App\Settings\PdoSiteSettingsRepository;
use App\Settings\SettingsEncryption;
use App\Settings\SiteSettingsService;
use App\Tool\PdoToolAuditRepository;

require __DIR__ . '/../vendor/autoload.php';

$usage = 'Usage: php bin/purge-expired.php [--event-retention-days=<days>] [--help]' . PHP_EOL
    . PHP_EOL
    . 'Delete expired tokens, sessions, passkey challenges and rate-limit' . PHP_EOL
    . 'buckets, and security events, tool audit rows and expired ban rows' . PHP_EOL
    . 'older than the retention period. Prints a JSON counts object.' . PHP_EOL
    . PHP_EOL
    . 'Options:' . PHP_EOL
    . '  --event-retention-days=<days>  Retention in days for security events,' . PHP_EOL
    . '                                 tool audit and expired bans (default: the' . PHP_EOL
    . '                                 retention.security_event_days site setting' . PHP_EOL
    . '                                 when set, else 180; must be positive).' . PHP_EOL
    . '  --help                         Show this help and exit.' . PHP_EOL;

$retentionDays = null;
$arguments = isset($argv) ? array_slice($argv, 1) : [];

foreach ($arguments as $argument) {

    if ($argument === '--help') {
        fwrite(STDOUT, $usage);
        exit(0);
    }

    if (str_starts_with($argument, '--event-retention-days=')) {
        $value = substr($argument, strlen('--event-retention-days='));
        if (preg_match('/\A\d+\z/', $value) !== 1 || (int) $value < 1) {
            fwrite(STDERR, $usage);
            exit(2);
        }

        $retentionDays = (int) $value;
        continue;
    }

    fwrite(STDERR, $usage);
    exit(2);
}

try {
    $pdo = ConnectionFactory::createCmsConnection();
} catch (Throwable) {
    fwrite(STDERR, '{"error":"database_unavailable"}' . PHP_EOL);
    exit(1);
}

if ($retentionDays === null) {
    $retentionDays = 180;
    try {
        $settings = new SiteSettingsService(
            new PdoSiteSettingsRepository($pdo),
            new SettingsEncryption(static function (): string {
                $key = getenv('APP_KEY');

                return $key === false ? '' : $key;
            }),
        );
        $configuredRetentionDays = $settings->getInt('retention.security_event_days', null);
        if ($configuredRetentionDays !== null && $configuredRetentionDays < 1) {
            fwrite(STDERR, '{"error":"retention_invalid"}' . PHP_EOL);
            exit(1);
        }

        if ($configuredRetentionDays !== null) {
            $retentionDays = $configuredRetentionDays;
        }
    } catch (Throwable) {
        // Deleting with a guessed retention could destroy events the
        // site meant to keep, so an unreadable setting stops the purge
        // instead of falling back silently. Pass the argument explicitly
        // to purge without the settings table.
        fwrite(STDERR, '{"error":"retention_unavailable"}' . PHP_EOL);
        exit(1);
    }
}

$clock = static fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));

$service = new PurgeExpiredService(
    new PdoTokenRepository($pdo),
    new PdoSessionRepository($pdo),
    new PdoRateLimiter($pdo),
    new PdoSecurityEventRepository($pdo),
    new PdoPasskeyChallengeRepository($pdo),
    new PdoToolAuditRepository($pdo),
    new PdoWebsiteBanRepository($pdo),
    $clock,
);

$result = $service->purge($retentionDays);

$encoded = json_encode($result, JSON_PRETTY_PRINT);
if (!is_string($encoded)) {
    fwrite(STDERR, '{"error":"internal_error"}' . PHP_EOL);
    exit(1);
}

echo $encoded . PHP_EOL;

exit($result['errors'] === [] ? 0 : 1);
