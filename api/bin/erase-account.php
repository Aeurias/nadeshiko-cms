<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

use App\Auth\AdminAccountRepositoryInterface;
use App\Auth\CmsAccountRepositoryInterface;
use App\Auth\OAuth\OAuthIdentityRepositoryInterface;
use App\Auth\Passkey\PasskeyCredentialRepositoryInterface;
use App\Auth\PdoAccountRepository;
use App\Auth\PdoAdminAccountRepository;
use App\Auth\PdoCmsAccountRepository;
use App\Auth\PdoSecurityEventRepository;
use App\Auth\PdoTokenRepository;
use App\Auth\PdoWebsiteBanRepository;
use App\Auth\SecurityEventRepositoryInterface;
use App\Auth\Srp6Verifier;
use App\Auth\TokenRepositoryInterface;
use App\Auth\WebsiteBanRepositoryInterface;
use App\Database\ConnectionFactory;
use App\Session\PdoSessionRepository;
use App\Session\SessionRepositoryInterface;
use App\Auth\OAuth\PdoOAuthIdentityRepository;
use App\Auth\Passkey\PdoPasskeyChallengeRepository;
use App\Auth\Passkey\PdoPasskeyCredentialRepository;
use App\Tool\PdoToolAuditRepository;
use App\Tool\ToolAuditRepositoryInterface;

require __DIR__ . '/../vendor/autoload.php';

/**
 * Delete every passkey for one account, one capped listing at a time.
 *
 * listForAccount() returns at most 50 rows, so deleting only that
 * batch leaves the rest behind. Each pass deletes what the listing
 * returned and stops when the listing is empty. A pass that deletes
 * nothing would loop forever, so it fails instead.
 */
function eraseAllPasskeys(PasskeyCredentialRepositoryInterface $passkeys, int $accountId): int
{
    $deleted = 0;

    while (($batch = $passkeys->listForAccount($accountId)) !== []) {
        $deletedInBatch = 0;
        foreach ($batch as $credential) {
            if ($passkeys->delete($credential->id, $accountId)) {
                $deletedInBatch++;
            }
        }

        if ($deletedInBatch === 0) {
            throw new RuntimeException('Passkey erasure made no progress.');
        }

        $deleted += $deletedInBatch;
    }

    return $deleted;
}

/**
 * @param list<string> $arguments
 */
function eraseAccount(array $arguments): int
{
    $usage = 'Usage: php bin/erase-account.php <username> [--confirm]' . PHP_EOL
        . PHP_EOL
        . 'Erase CMS-side data for one game account: sessions, tokens,' . PHP_EOL
        . 'identities, passkeys, CMS identity row, admin grant and website' . PHP_EOL
        . 'ban are deleted; security events and tool audit rows are' . PHP_EOL
        . 'anonymized. The game account itself is never touched.' . PHP_EOL
        . PHP_EOL
        . 'Without --confirm this is a dry run that only prints counts.' . PHP_EOL;

    $usernameArg = null;
    $confirm = false;

    foreach ($arguments as $argument) {
        if ($argument === '--help') {
            fwrite(STDOUT, $usage);

            return 0;
        }

        if ($argument === '--confirm') {
            $confirm = true;
            continue;
        }

        if ($usernameArg === null && !str_starts_with($argument, '--')) {
            $usernameArg = $argument;
            continue;
        }

        fwrite(STDERR, $usage);

        return 2;
    }

    $username = $usernameArg === null ? '' : trim($usernameArg);
    $codePoints = mb_strlen($username, 'UTF-8');
    if ($username === '' || $codePoints < 1 || $codePoints > 17 || preg_match('/\A[^\x00-\x1F\x7F:]+\z/u', $username) !== 1) {
        fwrite(STDERR, $usage);

        return 2;
    }

    $canonicalUsername = Srp6Verifier::asciiUpperOnlyLatin($username);

    try {
        $cmsPdo = ConnectionFactory::createCmsConnection();
        $acorePdo = ConnectionFactory::createAcoreAuthConnection();
    } catch (Throwable) {
        fwrite(STDERR, '{"error":"database_unavailable"}' . PHP_EOL);

        return 1;
    }

    $accounts = new PdoAccountRepository($acorePdo);
    $cmsAccounts = new PdoCmsAccountRepository($cmsPdo);
    $sessions = new PdoSessionRepository($cmsPdo);
    $tokens = new PdoTokenRepository($cmsPdo);
    $identities = new PdoOAuthIdentityRepository($cmsPdo);
    $passkeys = new PdoPasskeyCredentialRepository($cmsPdo);
    $passkeyChallenges = new PdoPasskeyChallengeRepository($cmsPdo);
    $securityEvents = new PdoSecurityEventRepository($cmsPdo);
    $toolAudit = new PdoToolAuditRepository($cmsPdo);
    $admins = new PdoAdminAccountRepository($cmsPdo);
    $bans = new PdoWebsiteBanRepository($cmsPdo);

    try {
        $account = $accounts->findByUsername($canonicalUsername);
        if ($account === null) {
            fwrite(STDERR, '{"error":"account_not_found"}' . PHP_EOL);

            return 1;
        }

        $accountId = $account->id;

        if ($admins->isAdmin($accountId) && count($admins->listAdminIds()) === 1) {
            fwrite(STDERR, '{"error":"last_admin"}' . PHP_EOL);

            return 1;
        }

        // Counts come from direct queries where repositories only
        // expose capped listings; mutations go through repositories.
        $sessionCount = countRows($cmsPdo, 'SELECT COUNT(*) FROM sessions WHERE account_id = ?', [$accountId]);
        $toolAuditCount = countRows($cmsPdo, 'SELECT COUNT(*) FROM tool_audit WHERE actor_account_id = ?', [$accountId]);
        $passkeyCount = countRows($cmsPdo, 'SELECT COUNT(*) FROM passkey_credentials WHERE account_id = ?', [$accountId]);

        $identityRecords = $identities->listForAccount($accountId);
        $passkeyChallengeCount = countRows($cmsPdo, 'SELECT COUNT(*) FROM passkey_challenges WHERE account_id = ?', [$accountId]);

        $counts = [
            'sessions' => $sessionCount,
            'tokens' => $tokens->countForUsername($canonicalUsername),
            'security_events' => countRows($cmsPdo, 'SELECT COUNT(*) FROM security_events WHERE account_id = ?', [$accountId]),
            'oauth_identities' => count($identityRecords),
            'passkeys' => $passkeyCount,
            'passkey_challenges' => $passkeyChallengeCount,
            'cms_account' => $cmsAccounts->findByAccountId($accountId) === null ? 0 : 1,
            'admin_grant' => $admins->isAdmin($accountId) ? 1 : 0,
            'website_ban' => $bans->find($accountId) === null ? 0 : 1,
            'tool_audit' => $toolAuditCount,
        ];

        $output = [
            'mode' => $confirm ? 'confirm' : 'dry-run',
            'account_id' => $accountId,
            'counts' => $counts,
            'game_account' => 'unchanged',
        ];

        if ($confirm) {
            $sessions->deleteAllForAccount($accountId, null);
            $tokensDeleted = $tokens->deleteAllForUsername($canonicalUsername);

            $providers = [];
            foreach ($identityRecords as $identity) {
                $providers[$identity->provider] = true;
            }
            foreach (array_keys($providers) as $provider) {
                $identities->deleteForAccount($provider, $accountId);
            }

            $passkeysDeleted = eraseAllPasskeys($passkeys, $accountId);

            $passkeyChallenges->deleteForAccount($accountId);

            $cmsAccounts->deleteForAccount($accountId);
            $admins->revoke($accountId);
            $bans->unban($accountId);
            $securityAnonymized = $securityEvents->anonymizeForAccount($accountId);
            $toolAnonymized = $toolAudit->anonymizeForActor($accountId);

            $output['applied'] = [
                'sessions' => $counts['sessions'],
                'tokens' => $tokensDeleted,
                'oauth_identities' => $counts['oauth_identities'],
                'passkeys' => $passkeysDeleted,
                'passkey_challenges' => $counts['passkey_challenges'],
                'cms_account' => $counts['cms_account'],
                'admin_grant' => $counts['admin_grant'],
                'website_ban' => $counts['website_ban'],
                'security_events_anonymized' => $securityAnonymized,
                'tool_audit_anonymized' => $toolAnonymized,
            ];
        }

        fwrite(STDOUT, json_encode($output, JSON_THROW_ON_ERROR) . PHP_EOL);

        return 0;
    } catch (Throwable) {
        fwrite(STDERR, '{"error":"erasure_failed"}' . PHP_EOL);

        return 1;
    }
}

/**
 * @param list<int> $params
 */
function countRows(PDO $pdo, string $sql, array $params): int
{
    $statement = $pdo->prepare($sql);
    foreach ($params as $index => $value) {
        $statement->bindValue($index + 1, $value, PDO::PARAM_INT);
    }
    $statement->execute();

    return (int) $statement->fetchColumn();
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    exit(eraseAccount(isset($argv) ? array_slice($argv, 1) : []));
}
