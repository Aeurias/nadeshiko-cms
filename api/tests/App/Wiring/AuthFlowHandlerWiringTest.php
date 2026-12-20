<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App\Wiring;

use App\App\Http\AuthPageRenderer;
use App\App\Http\HttpSupport;
use App\App\Http\PasswordChangeNotifier;
use App\App\Wiring\AuthFlowHandlerWiring;
use App\Auth\PasswordPolicy;
use App\Auth\TokenService;
use App\Mail\EmailTokenLinkFactory;
use App\Mail\OutgoingEmail;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Tests\App\Support\FakeAccountRepository;
use App\Tests\App\Support\FakeMailer;
use App\Tests\App\Support\FakeTurnstile;
use App\Tests\Auth\InMemorySessionRepository;
use App\Tests\Auth\OAuth\FakeCmsAccountRepository;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The password-change handler only mails the stored address when the
 * wiring passes the mailer and the stored-email lookup through.
 */
final class AuthFlowHandlerWiringTest extends TestCase
{
    public function testPasswordChangeHandlerSendsTheNotificationMail(): void
    {
        $now = new DateTimeImmutable('2026-12-16T12:00:00+00:00');
        $clock = static fn (): DateTimeImmutable => $now;
        $tokens = new TokenService($clock);
        $sessions = new SessionService(new InMemorySessionRepository(), $clock, $tokens);
        $csrf = new CsrfService(static fn (): string => 'test-app-key');
        $http = new HttpSupport($csrf, $sessions, new FakeTurnstile(true));
        $pages = new AuthPageRenderer($csrf);
        $mailer = new FakeMailer();
        $storedEmailLookup = static fn (string $username): ?string => $username === 'HERO'
            ? 'hero@example.com'
            : null;

        $wiring = new AuthFlowHandlerWiring(
            $sessions,
            $http,
            $pages,
            new FakeCmsAccountRepository(true),
            $tokens,
            null,
            $mailer,
            new EmailTokenLinkFactory('https://wow.example.com'),
            new FakeAccountRepository(),
            new PasswordPolicy(),
            null,
            null,
            $storedEmailLookup,
        );

        $notifier = $this->privateProperty($wiring->passwordChange(), 'notifier');
        self::assertInstanceOf(PasswordChangeNotifier::class, $notifier);

        $notifier->notifyPasswordChanged('HERO');

        $sent = $mailer->sent[0] ?? null;
        self::assertInstanceOf(OutgoingEmail::class, $sent);
        self::assertSame('hero@example.com', $sent->to);
        self::assertSame('Your password was changed', $sent->subject);
    }

    private function privateProperty(object $object, string $property): mixed
    {
        return (new ReflectionProperty($object, $property))->getValue($object);
    }
}
