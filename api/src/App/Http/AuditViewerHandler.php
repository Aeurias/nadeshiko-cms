<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Auth\AdminAccountRepositoryInterface;
use App\Auth\SecurityEventRecord;
use App\Auth\SecurityEventRepositoryInterface;
use App\Auth\SecurityEventType;
use App\Tool\ToolAuditRecord;
use App\Tool\ToolAuditRepositoryInterface;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Admin audit-log viewer for one account: the merged
 * security-event and tool-run timeline.
 *
 * Needs a signed-in admin session; the isAdmin check reads
 * admin_accounts alone. The account comes only from the
 * account_id query parameter and must be a positive decimal
 * id. Security events come from listForAccount() and tool
 * runs from listForActor(), 50 of each, then the handler
 * merges them and sorts the timeline newest first. Each
 * timeline map carries display strings only: kind, label,
 * created_at and detail. No credential, token or command
 * text is ever read or shown here.
 */
final class AuditViewerHandler
{
    private const int LIST_LIMIT = 50;

    public function __construct(
        private readonly ProfileSessionResolver $resolver,
        private readonly AdminAccountRepositoryInterface $admins,
        private readonly SecurityEventRepositoryInterface $securityEvents,
        private readonly ToolAuditRepositoryInterface $toolAudit,
        private readonly AuthPageRenderer $pages,
    ) {
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $current = $this->resolver->resolve($request);
        if ($current === null) {
            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        if (!$this->admins->isAdmin($current->accountId)) {
            return HttpSupport::jsonResponse($response, 403, ['error' => 'forbidden']);
        }

        $params = $request->getQueryParams();
        // The profile card links here with no parameter; show the
        // signed-in administrator's own entries then. An explicitly
        // supplied but invalid value is still a 400.
        $accountId = array_key_exists('account_id', $params)
            ? self::accountIdFromQuery($request)
            : $current->accountId;
        if ($accountId === null) {
            return HttpSupport::jsonResponse($response, 400, ['error' => 'invalid_account']);
        }

        $entries = [];
        foreach ($this->securityEvents->listForAccount($accountId, self::LIST_LIMIT) as $record) {
            $entries[] = [
                'timestamp' => $record->createdAt->getTimestamp(),
                'event' => self::securityEvent($record),
            ];
        }

        foreach ($this->toolAudit->listForActor($accountId, self::LIST_LIMIT) as $record) {
            $entries[] = [
                'timestamp' => $record->createdAt->getTimestamp(),
                'event' => self::toolEvent($record),
            ];
        }

        usort(
            $entries,
            static fn (array $left, array $right): int => $right['timestamp'] <=> $left['timestamp'],
        );

        $timeline = [];
        foreach ($entries as $entry) {
            $timeline[] = $entry['event'];
        }

        return $this->pages->renderPublicPage($request, $response, 'admin/audit.twig', [
            'account_id' => $accountId,
            'timeline' => $timeline,
        ]);
    }

    private static function accountIdFromQuery(ServerRequestInterface $request): ?int
    {
        $value = $request->getQueryParams()['account_id'] ?? null;
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '' || !ctype_digit($trimmed)) {
            return null;
        }

        $accountId = (int) $trimmed;

        return $accountId > 0 ? $accountId : null;
    }

    /**
     * @return array{kind: string, kind_label: string, label: string, created_at: string, detail: string}
     */
    private static function securityEvent(SecurityEventRecord $record): array
    {
        $parts = [];
        if ($record->authMethod !== null) {
            $parts[] = 'Method: ' . $record->authMethod;
        }

        if ($record->ipAddress !== null) {
            $parts[] = 'IP address: ' . $record->ipAddress;
        }

        if ($record->userAgent !== null) {
            $parts[] = 'Device: ' . $record->userAgent;
        }

        return [
            'kind' => 'security',
            'kind_label' => 'Security event',
            'label' => self::eventLabel($record->eventType),
            'created_at' => self::formatUtc($record->createdAt),
            'detail' => implode(' · ', $parts),
        ];
    }

    /**
     * @return array{kind: string, kind_label: string, label: string, created_at: string, detail: string}
     */
    private static function toolEvent(ToolAuditRecord $record): array
    {
        $parts = [$record->success ? 'Completed' : 'Failed'];
        if ($record->characterName !== null) {
            $parts[] = 'Character: ' . $record->characterName;
        }

        if ($record->itemId !== null) {
            $parts[] = 'Item: ' . $record->itemId;
        }

        if ($record->errorClass !== null) {
            $parts[] = 'Error: ' . $record->errorClass;
        }

        return [
            'kind' => 'tool',
            'kind_label' => 'Tool run',
            'label' => self::toolLabel($record->tool),
            'created_at' => self::formatUtc($record->createdAt),
            'detail' => implode(' · ', $parts),
        ];
    }

    private static function eventLabel(SecurityEventType $type): string
    {
        return match ($type) {
            SecurityEventType::LoginSuccess => 'Signed in',
            SecurityEventType::LoginFailure => 'Sign in failed',
            SecurityEventType::Logout => 'Signed out',
            SecurityEventType::PasswordChanged => 'Password changed',
            SecurityEventType::PasswordResetCompleted => 'Password reset completed',
            SecurityEventType::EmailChanged => 'Email changed',
            SecurityEventType::EmailVerificationCompleted => 'Email verified',
            SecurityEventType::SessionRevoked => 'Session revoked',
            SecurityEventType::PasskeyRegistered => 'Passkey registered',
            SecurityEventType::OauthLinked => 'OAuth identity linked',
            SecurityEventType::OauthUnlinked => 'OAuth identity unlinked',
            SecurityEventType::AdminGranted => 'Admin granted',
            SecurityEventType::AdminRevoked => 'Admin revoked',
        };
    }

    private static function toolLabel(string $tool): string
    {
        return match ($tool) {
            'character.unstuck' => 'Unstuck a character',
            'send.items' => 'Sent items',
            'mail.return' => 'Returned mail',
            'item.restore' => 'Restored an item',
            'character.pdump' => 'Created a character dump',
            default => $tool,
        };
    }

    private static function formatUtc(DateTimeImmutable $timestamp): string
    {
        return $timestamp->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s') . ' UTC';
    }
}
