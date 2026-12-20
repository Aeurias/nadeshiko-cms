<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Account;

use App\Auth\AccountRepositoryInterface;
use App\Auth\CmsAccountRepositoryInterface;
use App\Auth\OAuth\OAuthIdentityRepositoryInterface;
use App\Auth\Passkey\PasskeyCredentialRepositoryInterface;
use App\Auth\SecurityEventRepositoryInterface;
use App\Characters\CharacterRepositoryInterface;
use App\Session\SessionRepositoryInterface;
use App\Tool\ToolAuditRepositoryInterface;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Builds one account's self-service data export document.
 *
 * Secrets are never exported: no salts, verifiers, session
 * or CSRF token hashes, passkey public keys, or provider
 * tokens (none are stored). This service never copies hash
 * or key fields into the payload. Sessions, passkeys, tool
 * audit and characters are capped at their repository limits
 * and flagged when capped; security events are keyset-paged
 * in full with no offset cap.
 */
final class DataExportService
{
    private const int SESSION_LIMIT = 200;

    private const int EVENT_PAGE_SIZE = 200;

    private const int TOOL_AUDIT_LIMIT = 200;

    private const int PASSKEY_LIMIT = 50;

    private const int CHARACTER_LIMIT = 50;

    public function __construct(
        private readonly AccountRepositoryInterface $accounts,
        private readonly CmsAccountRepositoryInterface $cmsAccounts,
        private readonly SessionRepositoryInterface $sessions,
        private readonly SecurityEventRepositoryInterface $securityEvents,
        private readonly OAuthIdentityRepositoryInterface $oauthIdentities,
        private readonly PasskeyCredentialRepositoryInterface $passkeys,
        private readonly ToolAuditRepositoryInterface $toolAudit,
        private readonly ?CharacterRepositoryInterface $characters = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function export(int $accountId): array
    {
        $account = $this->accounts->findById($accountId);
        $cms = $this->cmsAccounts->findByAccountId($accountId);
        $sessions = $this->exportSessions($accountId);
        $passkeys = $this->passkeys->listForAccount($accountId);
        $toolAudit = $this->toolAudit->listForActor($accountId, self::TOOL_AUDIT_LIMIT);
        $characters = $this->characters === null ? [] : $this->characters->listByAccountId($accountId);

        $data = [
            'generated_at' => self::formatUtc(new DateTimeImmutable('now', new DateTimeZone('UTC'))),
            'account' => $account === null ? null : [
                'id' => $account->id,
                'username' => $account->username,
            ],
            'cms_account' => $cms === null ? null : [
                'source' => $cms->source->value,
                'email' => $cms->email,
                'pending_email' => $cms->pendingEmail,
                'email_verified_at' => self::formatUtc($cms->emailVerifiedAt),
                'created_at' => self::formatUtc($cms->createdAt),
                'claimed_at' => self::formatUtc($cms->claimedAt),
                'last_login_at' => self::formatUtc($cms->lastLoginAt),
            ],
            'sessions' => $sessions,
            'security_events' => $this->exportSecurityEvents($accountId),
            'oauth_identities' => array_map(
                static fn ($identity): array => [
                    'provider' => $identity->provider,
                    'provider_user_id' => $identity->providerUserId,
                    'email' => $identity->email,
                    'created_at' => self::formatUtc($identity->createdAt),
                    'last_login_at' => self::formatUtc($identity->lastLoginAt),
                ],
                $this->oauthIdentities->listForAccount($accountId),
            ),
            'passkey_credentials' => array_map(
                static fn ($credential): array => [
                    'credential_id' => rtrim(strtr(base64_encode($credential->credentialId), '+/', '-_'), '='),
                    'name' => $credential->name,
                    'transports' => $credential->transports,
                    'sign_count' => $credential->signCount,
                    'created_at' => self::formatUtc($credential->createdAt),
                    'last_used_at' => self::formatUtc($credential->lastUsedAt),
                ],
                $passkeys,
            ),
            'tool_audit' => array_map(
                static fn ($run): array => [
                    'tool' => $run->tool,
                    'character_name' => $run->characterName,
                    'item_id' => $run->itemId,
                    'success' => $run->success,
                    'error_class' => $run->errorClass,
                    'created_at' => self::formatUtc($run->createdAt),
                ],
                $toolAudit,
            ),
            'characters' => array_map(
                static fn ($character): array => [
                    'guid' => $character->guid,
                    'name' => $character->name,
                    'level' => $character->level,
                    'class_id' => $character->classId,
                    'race_id' => $character->raceId,
                    'gender' => $character->gender,
                    'online' => $character->online,
                    'total_time_seconds' => $character->totalTimeSeconds,
                    'guild_id' => $character->guildId,
                ],
                $characters,
            ),
        ];

        if (count($sessions) >= self::SESSION_LIMIT) {
            $data['sessions_truncated'] = true;
        }

        if (count($passkeys) >= self::PASSKEY_LIMIT) {
            $data['passkey_credentials_truncated'] = true;
        }

        if (count($toolAudit) >= self::TOOL_AUDIT_LIMIT) {
            $data['tool_audit_truncated'] = true;
        }

        if (count($characters) >= self::CHARACTER_LIMIT) {
            $data['characters_truncated'] = true;
        }

        return $data;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function exportSessions(int $accountId): array
    {
        $sessions = [];
        foreach ($this->sessions->listForAccount($accountId, self::SESSION_LIMIT) as $session) {
            $sessions[] = [
                'created_at' => self::formatUtc($session->createdAt),
                'last_activity_at' => self::formatUtc($session->lastActivityAt),
                'idle_expires_at' => self::formatUtc($session->idleExpiresAt),
                'absolute_expires_at' => self::formatUtc($session->absoluteExpiresAt),
                'ip_address' => $session->ipAddress,
                'user_agent' => $session->userAgent,
                'auth_method' => $session->authMethod,
                'claim_restricted' => $session->claimRestricted,
            ];
        }

        return $sessions;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function exportSecurityEvents(int $accountId): array
    {
        $events = [];
        $cursor = null;
        do {
            $page = $this->securityEvents->listForAccountAfter($accountId, self::EVENT_PAGE_SIZE, $cursor);
            foreach ($page as $event) {
                $events[] = [
                    'type' => $event->eventType->value,
                    'auth_method' => $event->authMethod,
                    'ip_address' => $event->ipAddress,
                    'user_agent' => $event->userAgent,
                    'canonical_username' => $event->canonicalUsername,
                    'created_at' => self::formatUtc($event->createdAt),
                ];
            }
            $cursor = $page === [] ? $cursor : $page[count($page) - 1];
        } while (count($page) === self::EVENT_PAGE_SIZE);

        return $events;
    }

    private static function formatUtc(?DateTimeImmutable $value): ?string
    {
        return $value?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
