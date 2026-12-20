<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

use App\Database\ConnectionFactory;

require __DIR__ . '/../vendor/autoload.php';

$usage = 'Usage: php bin/migrate.php [--dry-run] [--help]' . PHP_EOL
    . PHP_EOL
    . 'Apply pending api/database/*.sql migrations to wow_cms in filename' . PHP_EOL
    . 'order. Each applied file is recorded with its SHA-256 checksum in' . PHP_EOL
    . 'schema_migrations, so unchanged files are skipped and a changed file' . PHP_EOL
    . 're-runs with a warning. Migrations are forward-only and written to be' . PHP_EOL
    . 're-runnable against an already migrated database. Prints a JSON summary.' . PHP_EOL
    . PHP_EOL
    . 'Options:' . PHP_EOL
    . '  --dry-run  List pending or changed migration files without applying them.' . PHP_EOL
    . '  --help     Show this help and exit.' . PHP_EOL;

/**
 * @return array<string, string> Recorded checksums keyed by migration filename.
 */
function recordedMigrations(PDO $pdo): array
{
    $table = $pdo->query(
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'schema_migrations'",
    );
    if ($table === false || (int) $table->fetchColumn() === 0) {
        return [];
    }

    $statement = $pdo->query('SELECT filename, sha256 FROM schema_migrations');
    if ($statement === false) {
        return [];
    }

    $recorded = [];
    while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
        if (is_string($row['filename'] ?? null) && is_string($row['sha256'] ?? null)) {
            $recorded[$row['filename']] = $row['sha256'];
        }
    }

    return $recorded;
}

$dryRun = false;
$arguments = isset($argv) ? array_slice($argv, 1) : [];

foreach ($arguments as $argument) {
    if ($argument === '--help') {
        fwrite(STDOUT, $usage);
        exit(0);
    }

    if ($argument === '--dry-run') {
        $dryRun = true;
        continue;
    }

    fwrite(STDERR, $usage);
    exit(2);
}

$databaseDir = __DIR__ . '/../database';
$globbed = glob($databaseDir . '/*.sql');
$files = $globbed === false ? [] : $globbed;
sort($files, SORT_STRING);

try {
    $pdo = ConnectionFactory::createCmsConnection();
} catch (Throwable) {
    fwrite(STDERR, '{"error":"database_unavailable"}' . PHP_EOL);
    exit(1);
}

$recorded = recordedMigrations($pdo);

if ($dryRun) {
    $pending = [];
    foreach ($files as $file) {
        $name = basename($file);
        $sql = file_get_contents($file);
        if ($sql === false) {
            fwrite(STDERR, json_encode(['error' => 'migration_read_failed', 'file' => $name], JSON_THROW_ON_ERROR) . PHP_EOL);
            exit(1);
        }

        $checksum = hash('sha256', $sql);
        if (($recorded[$name] ?? null) === $checksum) {
            continue;
        }

        if (isset($recorded[$name])) {
            fwrite(STDERR, json_encode(['warning' => 'migration_checksum_changed', 'file' => $name], JSON_THROW_ON_ERROR) . PHP_EOL);
        }

        $pending[] = $name;
    }

    fwrite(STDOUT, json_encode(['dry_run' => true, 'files' => $pending], JSON_THROW_ON_ERROR) . PHP_EOL);
    exit(0);
}

$pdo->exec(
    'CREATE TABLE IF NOT EXISTS schema_migrations ('
    . 'filename VARCHAR(255) NOT NULL, '
    . 'sha256 CHAR(64) NOT NULL, '
    . 'applied_at DATETIME NOT NULL, '
    . 'PRIMARY KEY (filename)'
    . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
);

$recordApplied = $pdo->prepare(
    'INSERT INTO schema_migrations (filename, sha256, applied_at) VALUES (?, ?, NOW()) '
    . 'ON DUPLICATE KEY UPDATE sha256 = ?, applied_at = NOW()',
);

$applied = [];
$skipped = 0;

foreach ($files as $file) {
    $name = basename($file);
    $sql = file_get_contents($file);
    if ($sql === false) {
        fwrite(STDERR, json_encode(['error' => 'migration_read_failed', 'file' => $name], JSON_THROW_ON_ERROR) . PHP_EOL);
        exit(1);
    }

    $checksum = hash('sha256', $sql);
    $recordedChecksum = $recorded[$name] ?? null;

    if ($recordedChecksum === $checksum) {
        $skipped++;
        continue;
    }

    if ($recordedChecksum !== null) {
        fwrite(STDERR, json_encode(['warning' => 'migration_checksum_changed', 'file' => $name], JSON_THROW_ON_ERROR) . PHP_EOL);
    }

    try {
        $pdo->exec($sql);
        $recordApplied->execute([$name, $checksum, $checksum]);
    } catch (Throwable) {
        fwrite(STDERR, json_encode(['error' => 'migration_failed', 'file' => $name], JSON_THROW_ON_ERROR) . PHP_EOL);
        exit(1);
    }

    $applied[] = $name;
}

fwrite(STDOUT, json_encode(['applied' => $applied, 'skipped' => $skipped], JSON_THROW_ON_ERROR) . PHP_EOL);
