<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Http\ProfileSessionsHandler;

final class ProfileSessionsRevokeTest extends ProfilePagesTestCase
{
    public function testRevokeForeignSessionHashAnswers404AndKeepsRecord(): void
    {
        $current = $this->sessionService->create(42, 'password');
        $foreign = $this->sessionService->create(7, 'password');
        $this->markStepUp($current);

        $response = $this->sessionsHandler->revoke(
            $this->postRequest('/profile/sessions/revoke', $this->sessionCookies($current), [
                '_csrf' => $current->rawCsrfToken,
                'session_token_hash' => $foreign->record->tokenHash,
            ]),
            $this->response(),
        );

        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString('"error":"session_not_found"', (string) $response->getBody());
        self::assertNotNull($this->sessionService->find($foreign->rawToken));
        self::assertSame(2, $this->sessionRepository->count());

        $missing = $this->sessionsHandler->revoke(
            $this->postRequest('/profile/sessions/revoke', $this->sessionCookies($current), [
                '_csrf' => $current->rawCsrfToken,
                'session_token_hash' => str_repeat('b', 64),
            ]),
            $this->response(),
        );
        self::assertSame(404, $missing->getStatusCode());
        self::assertSame((string) $response->getBody(), (string) $missing->getBody());
        self::assertSame(2, $this->sessionRepository->count());
    }

    public function testRevokeOwnOtherSessionRemovesIt(): void
    {
        $current = $this->sessionService->create(42, 'password');
        $other = $this->sessionService->create(42, 'password');
        $this->markStepUp($current);

        $response = $this->sessionsHandler->revoke(
            $this->postRequest('/profile/sessions/revoke', $this->sessionCookies($current), [
                '_csrf' => $current->rawCsrfToken,
                'session_token_hash' => $other->record->tokenHash,
            ]),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"status":"ok"', (string) $response->getBody());
        self::assertNull($this->sessionService->find($other->rawToken));
        self::assertNotNull($this->sessionService->find($current->rawToken));
        self::assertSame(1, $this->sessionRepository->count());
    }

    public function testRevokeCurrentSessionHashAnswers404(): void
    {
        $current = $this->sessionService->create(42, 'password');
        $this->markStepUp($current);

        $response = $this->sessionsHandler->revoke(
            $this->postRequest('/profile/sessions/revoke', $this->sessionCookies($current), [
                '_csrf' => $current->rawCsrfToken,
                'session_token_hash' => $current->record->tokenHash,
            ]),
            $this->response(),
        );

        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString('"error":"session_not_found"', (string) $response->getBody());
        self::assertNotNull($this->sessionService->find($current->rawToken));
        self::assertSame(1, $this->sessionRepository->count());
    }

    public function testRevokeWithWrongCsrfAnswers400AndLeavesSessionsIntact(): void
    {
        $current = $this->sessionService->create(42, 'password');
        $other = $this->sessionService->create(42, 'password');

        $response = $this->sessionsHandler->revoke(
            $this->postRequest('/profile/sessions/revoke', $this->sessionCookies($current), [
                '_csrf' => 'wrong-token',
                'session_token_hash' => $other->record->tokenHash,
            ]),
            $this->response(),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"csrf_failed"', (string) $response->getBody());
        self::assertNotNull($this->sessionService->find($other->rawToken));
        self::assertNotNull($this->sessionService->find($current->rawToken));
        self::assertSame(2, $this->sessionRepository->count());
    }

    public function testRevokeOthersKeepsCurrentSession(): void
    {
        $current = $this->sessionService->create(42, 'password');
        $other = $this->sessionService->create(42, 'password');
        $neighbour = $this->sessionService->create(7, 'password');
        $this->markStepUp($current);

        $response = $this->sessionsHandler->revokeOthers(
            $this->postRequest('/profile/sessions/revoke-others', $this->sessionCookies($current), [
                '_csrf' => $current->rawCsrfToken,
            ]),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"status":"ok"', (string) $response->getBody());
        self::assertNotNull($this->sessionService->find($current->rawToken));
        self::assertNull($this->sessionService->find($other->rawToken));
        self::assertNotNull($this->sessionService->find($neighbour->rawToken));
    }

    public function testRevokeWithoutStepUpAnswers403AndKeepsSessions(): void
    {
        $current = $this->sessionService->create(42, 'password');
        $other = $this->sessionService->create(42, 'password');

        $response = $this->sessionsHandler->revoke(
            $this->postRequest('/profile/sessions/revoke', $this->sessionCookies($current), [
                '_csrf' => $current->rawCsrfToken,
                'session_token_hash' => $other->record->tokenHash,
            ]),
            $this->response(),
        );

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('"error":"step_up_required"', (string) $response->getBody());
        self::assertNotNull($this->sessionService->find($other->rawToken));
        self::assertSame(2, $this->sessionRepository->count());
    }

    public function testRevokeOthersWithoutStepUpAnswers403AndKeepsSessions(): void
    {
        $current = $this->sessionService->create(42, 'password');
        $other = $this->sessionService->create(42, 'password');

        $response = $this->sessionsHandler->revokeOthers(
            $this->postRequest('/profile/sessions/revoke-others', $this->sessionCookies($current), [
                '_csrf' => $current->rawCsrfToken,
            ]),
            $this->response(),
        );

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('"error":"step_up_required"', (string) $response->getBody());
        self::assertNotNull($this->sessionService->find($other->rawToken));
        self::assertNotNull($this->sessionService->find($current->rawToken));
    }

    public function testRevokeWithStaleStepUpAnswers403(): void
    {
        $current = $this->sessionService->create(42, 'password');
        $other = $this->sessionService->create(42, 'password');
        $this->markStepUp($current);

        $this->now = $this->now->modify('+301 seconds');

        $response = $this->sessionsHandler->revoke(
            $this->postRequest('/profile/sessions/revoke', $this->sessionCookies($current), [
                '_csrf' => $current->rawCsrfToken,
                'session_token_hash' => $other->record->tokenHash,
            ]),
            $this->response(),
        );

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('"error":"step_up_required"', (string) $response->getBody());
        self::assertNotNull($this->sessionService->find($other->rawToken));
    }

    public function testRevokeWithFutureStepUpAnswers403(): void
    {
        $current = $this->sessionService->create(42, 'password');
        $other = $this->sessionService->create(42, 'password');
        $this->markStepUp($current);

        $this->now = $this->now->modify('-60 seconds');

        $response = $this->sessionsHandler->revoke(
            $this->postRequest('/profile/sessions/revoke', $this->sessionCookies($current), [
                '_csrf' => $current->rawCsrfToken,
                'session_token_hash' => $other->record->tokenHash,
            ]),
            $this->response(),
        );

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('"error":"step_up_required"', (string) $response->getBody());
        self::assertNotNull($this->sessionService->find($other->rawToken));
    }

    public function testRevokeWithCorrectPasswordPassesAndMarksStepUp(): void
    {
        $this->accountRepository->addAccount(42, 'PlayerOne', 'RightPass1');
        $current = $this->sessionService->create(42, 'password');
        $other = $this->sessionService->create(42, 'password');

        $response = $this->sessionsHandler->revoke(
            $this->postRequest('/profile/sessions/revoke', $this->sessionCookies($current), [
                '_csrf' => $current->rawCsrfToken,
                'session_token_hash' => $other->record->tokenHash,
                'current_password' => 'RightPass1',
            ]),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"status":"ok"', (string) $response->getBody());
        self::assertNull($this->sessionService->find($other->rawToken));

        $stored = $this->sessionService->find($current->rawToken);
        self::assertNotNull($stored);
        self::assertNotNull($stored->stepUpAt);
    }

    public function testRevokeWithWrongPasswordAnswers403AndDoesNotMarkStepUp(): void
    {
        $this->accountRepository->addAccount(42, 'PlayerOne', 'RightPass1');
        $current = $this->sessionService->create(42, 'password');
        $other = $this->sessionService->create(42, 'password');

        $response = $this->sessionsHandler->revoke(
            $this->postRequest('/profile/sessions/revoke', $this->sessionCookies($current), [
                '_csrf' => $current->rawCsrfToken,
                'session_token_hash' => $other->record->tokenHash,
                'current_password' => 'WrongPass1',
            ]),
            $this->response(),
        );

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('"error":"step_up_required"', (string) $response->getBody());
        self::assertNotNull($this->sessionService->find($other->rawToken));

        $stored = $this->sessionService->find($current->rawToken);
        self::assertNotNull($stored);
        self::assertNull($stored->stepUpAt);
    }

    public function testRevokeWithPasswordButNoAccountRepositoryAnswers403(): void
    {
        $handlerWithoutAccounts = new ProfileSessionsHandler(
            $this->sessionService,
            $this->sessionRepository,
            $this->httpForSessions,
            $this->pagesForSessions,
            $this->resolver,
        );
        $current = $this->sessionService->create(42, 'password');
        $other = $this->sessionService->create(42, 'password');

        $response = $handlerWithoutAccounts->revoke(
            $this->postRequest('/profile/sessions/revoke', $this->sessionCookies($current), [
                '_csrf' => $current->rawCsrfToken,
                'session_token_hash' => $other->record->tokenHash,
                'current_password' => 'RightPass1',
            ]),
            $this->response(),
        );

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('"error":"step_up_required"', (string) $response->getBody());
        self::assertNotNull($this->sessionService->find($other->rawToken));
    }

    public function testRevokeOthersWithCorrectPasswordPassesAndMarksStepUp(): void
    {
        $this->accountRepository->addAccount(42, 'PlayerOne', 'RightPass1');
        $current = $this->sessionService->create(42, 'password');
        $other = $this->sessionService->create(42, 'password');

        $response = $this->sessionsHandler->revokeOthers(
            $this->postRequest('/profile/sessions/revoke-others', $this->sessionCookies($current), [
                '_csrf' => $current->rawCsrfToken,
                'current_password' => 'RightPass1',
            ]),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"status":"ok"', (string) $response->getBody());
        self::assertNotNull($this->sessionService->find($current->rawToken));
        self::assertNull($this->sessionService->find($other->rawToken));

        $stored = $this->sessionService->find($current->rawToken);
        self::assertNotNull($stored);
        self::assertNotNull($stored->stepUpAt);
    }
}
