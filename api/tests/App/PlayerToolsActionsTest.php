<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\RateLimit\RateLimitScope;

final class PlayerToolsActionsTest extends PlayerToolsTestCase
{
    public function testMailReturnSuccessRunsVerifiedCommand(): void
    {
        $current = $this->sessionService->create(42, 'password');

        $response = $this->handler->mailReturn(
            $this->postRequest('/tools/mail-return', $this->sessionCookies($current), $this->signedInBody($current, [
                'character' => 'Testname',
                'mail_id' => '99',
            ])),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['.mail return Testname 99'], $this->executor->commands);
        self::assertSame(1, $this->limiter->check(RateLimitScope::ToolMailReturn->value, '42')->attempts);
    }

    public function testMailReturnRejectsInvalidMailIdWithoutCounting(): void
    {
        $current = $this->sessionService->create(42, 'password');

        foreach (['0', 'abc'] as $mailId) {
            $response = $this->handler->mailReturn(
                $this->postRequest('/tools/mail-return', $this->sessionCookies($current), $this->signedInBody($current, [
                    'character' => 'Testname',
                    'mail_id' => $mailId,
                ])),
                $this->response(),
            );
            self::assertSame(400, $response->getStatusCode());
            self::assertStringContainsString('"error":"invalid_mail"', (string) $response->getBody());
        }

        self::assertSame([], $this->executor->commands);
        self::assertSame(0, $this->limiter->check(RateLimitScope::ToolMailReturn->value, '42')->attempts);
    }

    public function testItemRestoreSuccessRunsVerifiedCommand(): void
    {
        $current = $this->sessionService->create(42, 'password');

        $response = $this->handler->itemRestore(
            $this->postRequest('/tools/item-restore', $this->sessionCookies($current), $this->signedInBody($current, [
                'character' => 'Testname',
                'restore_id' => '7',
            ])),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['.item restore 7 Testname'], $this->executor->commands);
        self::assertSame(1, $this->limiter->check(RateLimitScope::ToolItemRestore->value, '42')->attempts);
    }

    public function testItemRestoreRejectsInvalidRestoreIdWithoutCounting(): void
    {
        $current = $this->sessionService->create(42, 'password');

        $response = $this->handler->itemRestore(
            $this->postRequest('/tools/item-restore', $this->sessionCookies($current), $this->signedInBody($current, [
                'character' => 'Testname',
                'restore_id' => '-1',
            ])),
            $this->response(),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"error":"invalid_restore"', (string) $response->getBody());
        self::assertSame([], $this->executor->commands);
        self::assertSame(0, $this->limiter->check(RateLimitScope::ToolItemRestore->value, '42')->attempts);
    }

    public function testDumpSuccessRunsVerifiedCommand(): void
    {
        $current = $this->sessionService->create(42, 'password');

        $response = $this->handler->dump(
            $this->postRequest('/tools/dump', $this->sessionCookies($current), $this->signedInBody($current, [
                'character' => 'Testname',
            ])),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"status":"ok"', (string) $response->getBody());
        self::assertSame(['.pdump write testname.sql Testname'], $this->executor->commands);
        self::assertSame(1, $this->limiter->check(RateLimitScope::ToolDump->value, '42')->attempts);
    }

    public function testBrowserFormPostRedirectsBackWithASuccessNotice(): void
    {
        $current = $this->sessionService->create(42, 'password');

        $response = $this->handler->dump(
            $this->postRequest('/tools/dump', $this->sessionCookies($current), $this->signedInBody($current, [
                'character' => 'Testname',
            ]))->withHeader('Accept', 'text/html,application/xhtml+xml'),
            $this->response(),
        );

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/tools?notice=dump_written', $response->getHeaderLine('Location'));
    }

    public function testBrowserFormPostRedirectsBackWithTheRefusal(): void
    {
        $current = $this->sessionService->create(42, 'password');

        $response = $this->handler->mailReturn(
            $this->postRequest('/tools/mail-return', $this->sessionCookies($current), $this->signedInBody($current, [
                'character' => 'Testname',
                'mail_id' => '0',
            ]))->withHeader('Accept', 'text/html'),
            $this->response(),
        );

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/tools?error=invalid_mail', $response->getHeaderLine('Location'));
        self::assertSame([], $this->executor->commands);
    }
}
