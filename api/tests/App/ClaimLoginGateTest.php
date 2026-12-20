<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Http\AuthHandlers;
use App\App\Wiring\AuthHandlerDependencies;
use App\App\Wiring\RouteHandlers;
use App\App\Http\AuthPageRenderer;
use App\App\Http\ClaimHandler;
use App\App\Http\HttpSupport;
use App\App\Http\LoginHandler;
use App\App\Http\ProfileSessionResolver;
use App\App\Http\RegisterHandler;
use App\App\Routes;
use App\Auth\AccountRepositoryInterface;
use App\Auth\CmsAccountRecord;
use App\Auth\CmsAccountRepositoryInterface;
use App\Auth\CmsAccountSource;
use App\Auth\GameAccountRecord;
use App\Auth\PasswordPolicy;
use App\Auth\Srp6Verifier;
use App\Auth\TokenPurpose;
use App\Auth\TokenRecord;
use App\Auth\TokenRepositoryInterface;
use App\Auth\TokenService;
use App\Auth\TurnstileVerificationResult;
use App\Auth\TurnstileVerifierInterface;
use App\Mail\EmailTokenLinkFactory;
use App\Mail\MailDeliveryException;
use App\Mail\MailerInterface;
use App\Mail\OutgoingEmail;
use App\Session\CreatedSession;
use App\Session\CsrfService;
use App\Session\SessionRecord;
use App\Session\SessionService;
use App\Tests\Auth\InMemorySessionRepository;
use Closure;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App as SlimApplication;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use App\Tests\App\Support\ClaimHandlerTestCase;
use App\Tests\App\Support\ClaimFakeAccountRepository;
use App\Tests\App\Support\ClaimFakeCmsAccountRepository;
use App\Tests\App\Support\ClaimFakeMailer;
use App\Tests\App\Support\ClaimFakeTokenRepository;
use App\Tests\App\Support\ClaimFakeTurnstile;

final class ClaimLoginGateTest extends ClaimHandlerTestCase
{
    public function testLoginWithUnverifiedEmailCreatesClaimRestrictedSession(): void
    {
        $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');

        $response = $this->loginDirectly('PlayerOne', 'correct-horse');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            [['accountId' => 42, 'source' => CmsAccountSource::Claim]],
            $this->cmsAccounts->ensureCalls,
        );
        $record = $this->sessionRecordFromLoginResponse($response);
        self::assertNotNull($record);
        self::assertTrue($record->claimRestricted);
    }

    public function testLoginWithVerifiedEmailCreatesUnrestrictedSession(): void
    {
        $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');
        $this->seedVerifiedCmsAccount(42, 'hero@example.com');

        $response = $this->loginDirectly('PlayerOne', 'correct-horse');

        self::assertSame(200, $response->getStatusCode());
        $record = $this->sessionRecordFromLoginResponse($response);
        self::assertNotNull($record);
        self::assertFalse($record->claimRestricted);
    }

    public function testBrowserLoginWithUnverifiedEmailRedirectsToTheClaimForm(): void
    {
        $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');

        $response = $this->post('/auth/login', [
            'username' => 'PlayerOne',
            'password' => 'correct-horse',
            'cf-turnstile-response' => 'widget-token',
            'return' => '/profile',
        ]);

        // A claim restricted session cannot open profile pages, so the
        // browser form is sent to the claim form instead of a 401.
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/auth/claim', $response->getHeaderLine('Location'));
    }

    public function testBrowserLoginWithVerifiedEmailHonoursTheReturnPath(): void
    {
        $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');
        $this->seedVerifiedCmsAccount(42, 'hero@example.com');

        $response = $this->post('/auth/login', [
            'username' => 'PlayerOne',
            'password' => 'correct-horse',
            'cf-turnstile-response' => 'widget-token',
            'return' => '/profile',
        ]);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/profile', $response->getHeaderLine('Location'));
    }

    public function testClaimSubmitAsABrowserFormLandsOnTheNeutralPage(): void
    {
        $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');
        $restricted = $this->sessionService->create(42, 'password', claimRestricted: true);

        $claim = $this->post('/auth/claim', [
            'email' => 'hero@example.com',
            '_csrf' => $restricted->rawCsrfToken,
        ], $this->sessionCookies($restricted), accept: 'text/html');

        self::assertSame(200, $claim->getStatusCode());
        self::assertStringNotContainsString('"status":"ok"', (string) $claim->getBody());
    }

    public function testClaimSubmitWithAnInvalidEmailAsABrowserFormRerenders(): void
    {
        $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');
        $restricted = $this->sessionService->create(42, 'password', claimRestricted: true);

        $claim = $this->post('/auth/claim', [
            'email' => 'not-an-email',
            '_csrf' => $restricted->rawCsrfToken,
        ], $this->sessionCookies($restricted));

        self::assertSame(400, $claim->getStatusCode());
    }

    public function testResolverReturnsNullForClaimRestrictedSession(): void
    {
        $restricted = $this->sessionService->create(42, 'password', claimRestricted: true);
        $unrestricted = $this->sessionService->create(42, 'password', claimRestricted: false);

        self::assertNull($this->resolver->resolve(
            $this->getRequest('/profile/sessions', $this->sessionCookies($restricted)),
        ));
        $resolved = $this->resolver->resolve(
            $this->getRequest('/profile/sessions', $this->sessionCookies($unrestricted)),
        );
        self::assertNotNull($resolved);
        self::assertSame(42, $resolved->accountId);
    }
}
