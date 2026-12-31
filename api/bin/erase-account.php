<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

use App\Auth\AdminAccountRepositoryInterface;
use App\Auth\CmsAccountRecord;
use App\Auth\CmsAccountRepositoryInterface;
use App\Auth\OAuth\OAuthIdentityRecord;
use App\Auth\OAuth\OAuthIdentityRepositoryInterface;
use App\Auth\OAuth\PdoOAuthIdentityRepository;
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
use App\RateLimit\RateLimitScope;
use App\Session\PdoSessionRepository;
use App\Session\SessionRepositoryInterface;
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
 * @return array{rate_limit_buckets: int, announcements_anonymized: int, bot_rows_removed: int, ban_operator_refs_anonymized: int}
 */
function eraseAccountExtras(
    PDO $cmsPdo,
    int $accountId,
    string $canonicalUsername,
    ?CmsAccountRecord $cmsAccount,
): array {
    $identifiers = [$canonicalUsername];
    if ($cmsAccount !== null) {
        foreach ([$cmsAccount->email, $cmsAccount->pendingEmail] as $email) {
            if (is_string($email) && trim($email) !== '') {
                $identifiers[] = mb_strtolower(trim($email));
            }
        }
    }
    $identifiers = array_values(array_unique($identifiers));

    $bucketKeys = [];
    $accountScopes = [
        RateLimitScope::PasswordChange,
        RateLimitScope::ToolUnstuck,
        RateLimitScope::ToolMailReturn,
        RateLimitScope::ToolItemRestore,
        RateLimitScope::ToolDump,
        RateLimitScope::ToolRename,
        RateLimitScope::ToolCustomise,
        RateLimitScope::ToolRaceChange,
        RateLimitScope::ToolDeletedRestore,
    ];
    foreach ($accountScopes as $scope) {
        $bucketKeys[] = $scope->value . ':' . hash('sha256', $scope->value . ':' . (string) $accountId);
    }
    foreach ([RateLimitScope::LoginAccount, RateLimitScope::ResetAccount] as $scope) {
        foreach ($identifiers as $identifier) {
            $bucketKeys[] = $scope->value . ':' . hash('sha256', $scope->value . ':' . $identifier);
        }
    }
    $rateLimit = $cmsPdo->prepare(
        'DELETE FROM rate_limit_counters WHERE bucket_key IN (' . implode(',', array_fill(0, count($bucketKeys), '?')) . ')',
    );
    foreach ($bucketKeys as $index => $bucketKey) {
        $rateLimit->bindValue($index + 1, $bucketKey, PDO::PARAM_STR);
    }
    $rateLimit->execute();
    $rateLimitDeleted = $rateLimit->rowCount();

    $announcements = $cmsPdo->prepare('UPDATE announcements SET created_by = 0 WHERE created_by = ?');
    $announcements->bindValue(1, $accountId, PDO::PARAM_INT);
    $announcements->execute();
    $announcementsAnonymized = $announcements->rowCount();

    $botRows = 0;
    $botAccount = $cmsPdo->prepare('DELETE FROM bot_excluded_accounts WHERE account_id = ?');
    $botAccount->bindValue(1, $accountId, PDO::PARAM_INT);
    $botAccount->execute();
    $botRows += $botAccount->rowCount();
    foreach ($identifiers as $identifier) {
        $botCharacters = $cmsPdo->prepare('DELETE FROM bot_excluded_characters WHERE added_by = ?');
        $botCharacters->bindValue(1, $identifier, PDO::PARAM_STR);
        $botCharacters->execute();
        $botRows += $botCharacters->rowCount();
        $botOperators = $cmsPdo->prepare('UPDATE bot_excluded_accounts SET added_by = NULL WHERE added_by = ?');
        $botOperators->bindValue(1, $identifier, PDO::PARAM_STR);
        $botOperators->execute();
        $botOperatorsChars = $cmsPdo->prepare('UPDATE bot_excluded_characters SET added_by = NULL WHERE added_by = ?');
        $botOperatorsChars->bindValue(1, $identifier, PDO::PARAM_STR);
        $botOperatorsChars->execute();
    }

    $bans = $cmsPdo->prepare('UPDATE website_bans SET banned_by = 0 WHERE banned_by = ?');
    $bans->bindValue(1, $accountId, PDO::PARAM_INT);
    $bans->execute();

    return [
        'rate_limit_buckets' => $rateLimitDeleted,
        'announcements_anonymized' => $announcementsAnonymized,
        'bot_rows_removed' => $botRows,
        'ban_operator_refs_anonymized' => $bans->rowCount(),
    ];
}

/**
 * @param list<string> $arguments
 */
function eraseAccountUsage(): string
{
    return 'Usage: php bin/erase-account.php <username> [--confirm]' . PHP_EOL
        . PHP_EOL
        . 'Erase CMS-side data for one game account: sessions, tokens,' . PHP_EOL
        . 'identities, passkeys, CMS identity row, admin grant and website' . PHP_EOL
        . 'ban are deleted; security events and tool audit rows are' . PHP_EOL
        . 'anonymized. The game account itself is never touched.' . PHP_EOL
        . PHP_EOL
        . 'Without --confirm this is a dry run that only prints counts.' . PHP_EOL;
}

/**
 * @param list<string> $arguments
 * @return array{username: string, confirm: bool}|int
 */
function parseEraseAccountArguments(array $arguments, string $usage): array|int
{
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
    if (!isValidEraseUsername($username)) {
        fwrite(STDERR, $usage);

        return 2;
    }

    return ['username' => $username, 'confirm' => $confirm];
}

function isValidEraseUsername(string $username): bool
{
    if ($username === '') {
        return false;
    }

    $codePoints = mb_strlen($username, 'UTF-8');

    return $codePoints >= 1
        && $codePoints <= 17
        && preg_match('/\A[^\x00-\x1F\x7F:]+\z/u', $username) === 1;
}

/**
 * @return array{
 *     accounts: PdoAccountRepository,
 *     cmsAccounts: PdoCmsAccountRepository,
 *     sessions: PdoSessionRepository,
 *     tokens: PdoTokenRepository,
 *     identities: PdoOAuthIdentityRepository,
 *     passkeys: PdoPasskeyCredentialRepository,
 *     passkeyChallenges: PdoPasskeyChallengeRepository,
 *     securityEvents: PdoSecurityEventRepository,
 *     toolAudit: PdoToolAuditRepository,
 *     admins: PdoAdminAccountRepository,
 *     bans: PdoWebsiteBanRepository
 * }
 */
function eraseAccountRepositories(PDO $cmsPdo, PDO $acorePdo): array
{
    return [
        'accounts' => new PdoAccountRepository($acorePdo),
        'cmsAccounts' => new PdoCmsAccountRepository($cmsPdo),
        'sessions' => new PdoSessionRepository($cmsPdo),
        'tokens' => new PdoTokenRepository($cmsPdo),
        'identities' => new PdoOAuthIdentityRepository($cmsPdo),
        'passkeys' => new PdoPasskeyCredentialRepository($cmsPdo),
        'passkeyChallenges' => new PdoPasskeyChallengeRepository($cmsPdo),
        'securityEvents' => new PdoSecurityEventRepository($cmsPdo),
        'toolAudit' => new PdoToolAuditRepository($cmsPdo),
        'admins' => new PdoAdminAccountRepository($cmsPdo),
        'bans' => new PdoWebsiteBanRepository($cmsPdo),
    ];
}

/**
 * @param array{
 *     accounts: PdoAccountRepository,
 *     cmsAccounts: PdoCmsAccountRepository,
 *     sessions: PdoSessionRepository,
 *     tokens: PdoTokenRepository,
 *     identities: PdoOAuthIdentityRepository,
 *     passkeys: PdoPasskeyCredentialRepository,
 *     passkeyChallenges: PdoPasskeyChallengeRepository,
 *     securityEvents: PdoSecurityEventRepository,
 *     toolAudit: PdoToolAuditRepository,
 *     admins: PdoAdminAccountRepository,
 *     bans: PdoWebsiteBanRepository
 * } $services
 * @return array{counts: array<string, int>, identityRecords: list<OAuthIdentityRecord>}
 */
function eraseAccountCounts(
    array $services,
    PDO $cmsPdo,
    int $accountId,
    string $canonicalUsername,
): array {
    // Counts come from direct queries where repositories only
    // expose capped listings; mutations go through repositories.
    $identityRecords = $services['identities']->listForAccount($accountId);
    $counts = [
        'sessions' => countRows($cmsPdo, 'SELECT COUNT(*) FROM sessions WHERE account_id = ?', [$accountId]),
        'tokens' => $services['tokens']->countForUsername($canonicalUsername),
        'security_events' => countRows($cmsPdo, 'SELECT COUNT(*) FROM security_events WHERE account_id = ?', [$accountId]),
        'oauth_identities' => count($identityRecords),
        'passkeys' => countRows($cmsPdo, 'SELECT COUNT(*) FROM passkey_credentials WHERE account_id = ?', [$accountId]),
        'passkey_challenges' => countRows($cmsPdo, 'SELECT COUNT(*) FROM passkey_challenges WHERE account_id = ?', [$accountId]),
        'cms_account' => $services['cmsAccounts']->findByAccountId($accountId) === null ? 0 : 1,
        'admin_grant' => $services['admins']->isAdmin($accountId) ? 1 : 0,
        'website_ban' => $services['bans']->find($accountId) === null ? 0 : 1,
        'tool_audit' => countRows($cmsPdo, 'SELECT COUNT(*) FROM tool_audit WHERE actor_account_id = ?', [$accountId]),
    ];

    return ['counts' => $counts, 'identityRecords' => $identityRecords];
}

/**
 * @param array{
 *     accounts: PdoAccountRepository,
 *     cmsAccounts: PdoCmsAccountRepository,
 *     sessions: PdoSessionRepository,
 *     tokens: PdoTokenRepository,
 *     identities: PdoOAuthIdentityRepository,
 *     passkeys: PdoPasskeyCredentialRepository,
 *     passkeyChallenges: PdoPasskeyChallengeRepository,
 *     securityEvents: PdoSecurityEventRepository,
 *     toolAudit: PdoToolAuditRepository,
 *     admins: PdoAdminAccountRepository,
 *     bans: PdoWebsiteBanRepository
 * } $services
 * @param array<string, int> $counts
 * @param list<OAuthIdentityRecord> $identityRecords
 * @return array<string, int>
 */
function applyEraseAccount(
    array $services,
    PDO $cmsPdo,
    int $accountId,
    string $canonicalUsername,
    array $counts,
    array $identityRecords,
): array {
    $services['sessions']->deleteAllForAccount($accountId, null);
    $tokensDeleted = $services['tokens']->deleteAllForUsername($canonicalUsername);

    $providers = [];
    foreach ($identityRecords as $identity) {
        $providers[$identity->provider] = true;
    }
    foreach (array_keys($providers) as $provider) {
        $services['identities']->deleteForAccount($provider, $accountId);
    }

    $passkeysDeleted = eraseAllPasskeys($services['passkeys'], $accountId);
    $services['passkeyChallenges']->deleteForAccount($accountId);
    $cmsAccount = $services['cmsAccounts']->findByAccountId($accountId);
    $services['cmsAccounts']->deleteForAccount($accountId);
    $services['admins']->revoke($accountId);
    $services['bans']->unban($accountId);
    $extraErasure = eraseAccountExtras($cmsPdo, $accountId, $canonicalUsername, $cmsAccount);
    $securityAnonymized = $services['securityEvents']->anonymizeForAccount($accountId);
    $toolAnonymized = $services['toolAudit']->anonymizeForActor($accountId);

    return [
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
        'rate_limit_buckets' => $extraErasure['rate_limit_buckets'],
        'announcements_anonymized' => $extraErasure['announcements_anonymized'],
        'bot_rows_removed' => $extraErasure['bot_rows_removed'],
        'ban_operator_refs_anonymized' => $extraErasure['ban_operator_refs_anonymized'],
    ];
}

/**
 * @param list<string> $arguments
 */
function eraseAccount(array $arguments): int
{
    $usage = eraseAccountUsage();
    $parsed = parseEraseAccountArguments($arguments, $usage);
    if (is_int($parsed)) {
        return $parsed;
    }

    $username = $parsed['username'];
    $confirm = $parsed['confirm'];
    $canonicalUsername = Srp6Verifier::asciiUpperOnlyLatin($username);

    try {
        $cmsPdo = ConnectionFactory::createCmsConnection();
        $acorePdo = ConnectionFactory::createAcoreAuthConnection();
    } catch (Throwable) {
        fwrite(STDERR, '{"error":"database_unavailable"}' . PHP_EOL);

        return 1;
    }

    $services = eraseAccountRepositories($cmsPdo, $acorePdo);

    try {
        $account = $services['accounts']->findByUsername($canonicalUsername);
        if ($account === null) {
            fwrite(STDERR, '{"error":"account_not_found"}' . PHP_EOL);

            return 1;
        }

        $accountId = $account->id;

        if ($services['admins']->isAdmin($accountId) && count($services['admins']->listAdminIds()) === 1) {
            fwrite(STDERR, '{"error":"last_admin"}' . PHP_EOL);

            return 1;
        }

        $erasure = eraseAccountCounts($services, $cmsPdo, $accountId, $canonicalUsername);
        $counts = $erasure['counts'];

        $output = [
            'mode' => $confirm ? 'confirm' : 'dry-run',
            'account_id' => $accountId,
            'counts' => $counts,
            'game_account' => 'unchanged',
        ];

        if ($confirm) {
            $cmsPdo->beginTransaction();
            try {
                $output['applied'] = applyEraseAccount(
                    $services,
                    $cmsPdo,
                    $accountId,
                    $canonicalUsername,
                    $counts,
                    $erasure['identityRecords'],
                );
                $cmsPdo->commit();
            } catch (Throwable $exception) {
                if ($cmsPdo->inTransaction()) {
                    $cmsPdo->rollBack();
                }

                throw $exception;
            }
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
