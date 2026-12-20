<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

use App\Auth\AdminBootstrapService;
use App\Auth\PdoAccountRepository;
use App\Auth\PdoAdminAccountRepository;
use App\Auth\PdoCmsAccountRepository;
use App\Auth\PdoSecurityEventRepository;
use App\Auth\Srp6Verifier;
use App\Database\ConnectionFactory;

require __DIR__ . '/../vendor/autoload.php';

function adminUsage(): string
{
    return "Usage: php bin/admin.php promote <username> [--by=NAME] [--force]\n"
        . "       php bin/admin.php demote <username>\n"
        . "       php bin/admin.php list\n"
        . "\n"
        . "Grant or remove the CMS admin role for one game account.\n"
        . "Promotion requires a verified CMS email for the account.\n"
        . "The last remaining admin cannot be demoted.\n"
        . "--by=NAME records who ran the promote (trimmed, capped at 64 characters).\n"
        . "Once an admin exists, promoting another requires --force.\n"
        . "Output is JSON. Failures print a scrubbed error to STDERR.\n";
}

$args = array_slice($argv ?? [], 1);

if (in_array('--help', $args, true) || in_array('-h', $args, true)) {
    echo adminUsage();
    exit(0);
}

if ($args === []) {
    fwrite(STDERR, adminUsage());
    exit(2);
}

$command = $args[0];
$rest = array_slice($args, 1);
$username = null;
$grantedBy = null;
$force = false;

if ($command === 'promote') {
    foreach ($rest as $arg) {
        if ($arg === '--force') {
            $force = true;
        } elseif (str_starts_with($arg, '--by=')) {
            $value = substr($arg, strlen('--by='));
            if ($value === '') {
                fwrite(STDERR, adminUsage());
                exit(2);
            }

            $grantedBy = $value;
        } elseif (str_starts_with($arg, '--') || $username !== null) {
            fwrite(STDERR, adminUsage());
            exit(2);
        } else {
            $username = $arg;
        }
    }

    if ($username === null) {
        fwrite(STDERR, adminUsage());
        exit(2);
    }
} elseif ($command === 'demote') {
    foreach ($rest as $arg) {
        if (str_starts_with($arg, '--') || $username !== null) {
            fwrite(STDERR, adminUsage());
            exit(2);
        }

        $username = $arg;
    }

    if ($username === null) {
        fwrite(STDERR, adminUsage());
        exit(2);
    }
} elseif ($command === 'list') {
    if ($rest !== []) {
        fwrite(STDERR, adminUsage());
        exit(2);
    }
} else {
    fwrite(STDERR, adminUsage());
    exit(2);
}

try {
    $authPdo = ConnectionFactory::createAcoreAuthConnection();
    $cmsPdo = ConnectionFactory::createCmsConnection();
    $accounts = new PdoAccountRepository($authPdo);
    $service = new AdminBootstrapService(
        $accounts,
        new PdoCmsAccountRepository($cmsPdo),
        new PdoAdminAccountRepository($cmsPdo),
        new PdoSecurityEventRepository($cmsPdo),
    );

    if ($command === 'promote') {
        // After the first admin, promotion is a deliberate act:
        // refuse silently-blessed second runs unless --force.
        $existingAdmins = $service->listAdmins();
        $target = $accounts->findByUsername(Srp6Verifier::asciiUpperOnlyLatin($username));
        $targetIsAdmin = $target !== null && in_array($target->id, array_column($existingAdmins, 'accountId'), true);
        if ($existingAdmins !== [] && !$targetIsAdmin && !$force) {
            fwrite(STDERR, (string) json_encode([
                'error' => 'admin_exists',
                'hint' => 'An admin already exists. Re-run with --force to promote another.',
            ]));
            exit(1);
        }

        $payload = [
            'account_id' => $service->promoteByUsername($username, $grantedBy),
            'admin' => true,
        ];
    } elseif ($command === 'demote') {
        $service->demoteByUsername($username);
        $account = $accounts->findByUsername(Srp6Verifier::asciiUpperOnlyLatin($username));
        if ($account === null) {
            throw new RuntimeException('Demoted account could not be resolved.');
        }

        $payload = [
            'account_id' => $account->id,
            'admin' => false,
        ];
    } else {
        $admins = [];
        foreach ($service->listAdmins() as $admin) {
            $admins[] = [
                'account_id' => $admin['accountId'],
                'username' => $admin['username'],
            ];
        }

        $payload = ['admins' => $admins];
    }

    $json = json_encode($payload);
    if ($json === false) {
        throw new RuntimeException('Could not encode the admin result.');
    }

    echo $json . PHP_EOL;
} catch (Throwable) {
    fwrite(STDERR, '{"error":"admin_bootstrap_failed"}' . PHP_EOL);
    exit(1);
}

exit(0);
