<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Auth\SecurityEventRepositoryInterface;
use App\Auth\SecurityEventType;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The account's security activity page.
 *
 * Events come only from the signed-in session's account id.
 * The match is exhaustive over the closed event enum, so a
 * new event type fails analysis until it gets a label here.
 */
final class SecurityActivityHandler
{
    public function __construct(
        private readonly ProfileSessionResolver $resolver,
        private readonly SecurityEventRepositoryInterface $securityEvents,
        private readonly AuthPageRenderer $pages,
    ) {
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $current = $this->resolver->resolve($request);
        if ($current === null) {
            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        $events = [];
        foreach ($this->securityEvents->listForAccount($current->accountId, 50) as $record) {
            $events[] = [
                'event_label' => self::eventLabel($record->eventType),
                'created_at' => self::formatUtc($record->createdAt),
                'ip_address' => $record->ipAddress,
                'user_agent' => $record->userAgent,
                'auth_method' => $record->authMethod,
            ];
        }

        return $this->pages->renderPublicPage($request, $response, 'profile/security-activity.twig', [
            'events' => $events,
        ]);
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

    private static function formatUtc(DateTimeImmutable $timestamp): string
    {
        return $timestamp->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s') . ' UTC';
    }
}
