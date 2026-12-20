<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Http\ProfileStepUpHandler;

final class ProfileStepUpTest extends ProfilePagesTestCase
{
    private function handler(): ProfileStepUpHandler
    {
        return new ProfileStepUpHandler(
            $this->resolver,
            $this->sessionService,
            $this->httpForSessions,
            $this->pagesForSessions,
            $this->accountRepository,
        );
    }

    public function testShowRendersThePageWithTheRequestedReturnPath(): void
    {
        $current = $this->sessionService->create(42, 'password');

        $response = $this->handler()->show(
            $this->getRequest('/profile/step-up?return=%2Fprofile%2Fdata-export', $this->sessionCookies($current)),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('profile/step-up.twig', $this->lastTemplate);
        self::assertSame('/profile/data-export', $this->lastPageData['return_path']);
    }

    public function testShowRejectsAnOffsiteReturnPath(): void
    {
        $current = $this->sessionService->create(42, 'password');

        $this->handler()->show(
            $this->getRequest('/profile/step-up?return=https%3A%2F%2Fevil.example', $this->sessionCookies($current)),
            $this->response(),
        );

        self::assertSame('/profile', $this->lastPageData['return_path']);
    }

    public function testShowWithoutASessionRedirectsToSignIn(): void
    {
        $response = $this->handler()->show($this->getRequest('/profile/step-up'), $this->response());

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/auth/login', $response->getHeaderLine('Location'));
    }

    public function testCorrectPasswordMarksTheStepUpAndReturns(): void
    {
        $this->accountRepository->addAccount(42, 'Yuru', 'Correct-Horse-1');
        $current = $this->sessionService->create(42, 'password');

        $response = $this->handler()->submit(
            $this->postRequest('/profile/step-up', $this->sessionCookies($current), [
                '_csrf' => $current->rawCsrfToken,
                'return' => '/profile/passkeys',
                'current_password' => 'Correct-Horse-1',
            ]),
            $this->response(),
        );

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/profile/passkeys', $response->getHeaderLine('Location'));
        self::assertNotNull($this->sessionService->find($current->rawToken)?->stepUpAt);
    }

    public function testWrongPasswordKeepsTheStepUpUnset(): void
    {
        $this->accountRepository->addAccount(42, 'Yuru', 'Correct-Horse-1');
        $current = $this->sessionService->create(42, 'password');

        $response = $this->handler()->submit(
            $this->postRequest('/profile/step-up', $this->sessionCookies($current), [
                '_csrf' => $current->rawCsrfToken,
                'return' => '/profile/passkeys',
                'current_password' => 'Wrong-Pass-99',
            ]),
            $this->response(),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('profile/step-up.twig', $this->lastTemplate);
        self::assertSame('That password was not accepted.', $this->lastPageData['error']);
        self::assertNull($this->sessionService->find($current->rawToken)?->stepUpAt);
    }

    public function testSubmitRequiresTheSessionCsrfToken(): void
    {
        $this->accountRepository->addAccount(42, 'Yuru', 'Correct-Horse-1');
        $current = $this->sessionService->create(42, 'password');

        $response = $this->handler()->submit(
            $this->postRequest('/profile/step-up', $this->sessionCookies($current), [
                '_csrf' => 'wrong-token',
                'current_password' => 'Correct-Horse-1',
            ]),
            $this->response(),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertNull($this->sessionService->find($current->rawToken)?->stepUpAt);
    }
}
