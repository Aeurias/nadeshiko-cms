<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Http\HttpSupport;
use App\App\Http\Support\FormValues;
use App\Auth\TurnstileVerificationResult;
use App\Auth\TurnstileVerifierInterface;
use App\RateLimit\RateLimiterInterface;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Tests\App\Support\FakeTurnstile;
use App\Tests\App\Support\HandlerTestCase;
use App\Tests\Auth\InMemorySessionRepository;
use Closure;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

final class ClientIpTest extends HandlerTestCase
{
    public function testPeerWinsOverSpoofedForwardedForWithoutTrust(): void
    {
        $request = $this->requestWith('192.0.2.10', '203.0.113.5');

        self::assertSame('192.0.2.10', FormValues::clientIp($request));
    }

    public function testTrustedProxyUsesRightmostUntrustedHop(): void
    {
        // The leftmost entry is client-supplied spoofing: only the
        // rightmost untrusted hop, appended by the trusted proxy
        // itself, may name the client.
        $request = $this->requestWith('10.0.0.1', '198.51.100.9, 203.0.113.5');

        self::assertSame('203.0.113.5', FormValues::clientIp($request, ['10.0.0.1']));
    }

    public function testTrustedChainHopsAreSkipped(): void
    {
        $request = $this->requestWith('10.0.0.1', '203.0.113.5, 10.0.0.2, 10.0.0.3');

        self::assertSame(
            '203.0.113.5',
            FormValues::clientIp($request, ['10.0.0.1', '10.0.0.2', '10.0.0.3']),
        );
    }

    public function testUntrustedPeerForwardedForIsIgnored(): void
    {
        $request = $this->requestWith('198.51.100.1', '203.0.113.5');

        self::assertSame('198.51.100.1', FormValues::clientIp($request, ['10.0.0.1']));
    }

    public function testIpv4CidrMatchAndMiss(): void
    {
        $trusted = ['10.0.0.0/8'];

        $matchingPeer = $this->requestWith('10.1.2.3', '203.0.113.5');
        self::assertSame('203.0.113.5', FormValues::clientIp($matchingPeer, $trusted));

        $missingPeer = $this->requestWith('192.168.1.1', '203.0.113.5');
        self::assertSame('192.168.1.1', FormValues::clientIp($missingPeer, $trusted));

        // A hop inside the CIDR is trusted and skipped too.
        $matchingHop = $this->requestWith('10.0.0.1', '203.0.113.5, 10.9.9.9');
        self::assertSame('203.0.113.5', FormValues::clientIp($matchingHop, $trusted));
    }

    public function testIpv6MatchesExactlyOnly(): void
    {
        $matchingPeer = $this->requestWith('2001:db8::1', '2001:db8:1::9');
        self::assertSame('2001:db8:1::9', FormValues::clientIp($matchingPeer, ['2001:db8::1']));

        // Expanded and compressed spellings of the same address match.
        $expandedTrust = $this->requestWith('2001:db8::1', '2001:db8:1::9');
        self::assertSame(
            '2001:db8:1::9',
            FormValues::clientIp($expandedTrust, ['2001:0db8:0000:0000:0000:0000:0000:0001']),
        );

        $missingPeer = $this->requestWith('2001:db8::2', '2001:db8:1::9');
        self::assertSame('2001:db8::2', FormValues::clientIp($missingPeer, ['2001:db8::1']));

        // IPv6 CIDR entries carry no meaning and are ignored.
        $cidrPeer = $this->requestWith('2001:db8::1', '2001:db8:1::9');
        self::assertSame('2001:db8::1', FormValues::clientIp($cidrPeer, ['2001:db8::/32']));
    }

    public function testMalformedForwardedEntriesAreSkipped(): void
    {
        $trusted = ['10.0.0.1'];

        $leadingGarbage = $this->requestWith('10.0.0.1', 'garbage, 203.0.113.5');
        self::assertSame('203.0.113.5', FormValues::clientIp($leadingGarbage, $trusted));

        $trailingGarbage = $this->requestWith('10.0.0.1', '203.0.113.5, not-an-ip');
        self::assertSame('203.0.113.5', FormValues::clientIp($trailingGarbage, $trusted));

        $allGarbage = $this->requestWith('10.0.0.1', 'garbage, also-garbage');
        self::assertSame('10.0.0.1', FormValues::clientIp($allGarbage, $trusted));
    }

    public function testAllTrustedChainReturnsLeftmostHop(): void
    {
        $request = $this->requestWith('10.0.0.1', '10.0.0.2, 10.0.0.3');

        self::assertSame('10.0.0.2', FormValues::clientIp($request, ['10.0.0.1', '10.0.0.2', '10.0.0.3']));
    }

    public function testXRealIpIsIgnored(): void
    {
        $realIpOnly = $this->requestWith('10.0.0.1', null, '203.0.113.5');
        self::assertSame('10.0.0.1', FormValues::clientIp($realIpOnly, ['10.0.0.1']));

        $bothHeaders = $this->requestWith('10.0.0.1', '203.0.113.5', '198.51.100.9');
        self::assertSame('203.0.113.5', FormValues::clientIp($bothHeaders, ['10.0.0.1']));
    }

    public function testEmptyRemoteAddrReturnsEmpty(): void
    {
        $request = $this->requestWith('', '203.0.113.5');

        self::assertSame('', FormValues::clientIp($request, ['10.0.0.1']));
        self::assertSame('', FormValues::clientIp($request));
    }

    public function testInvalidTrustedEntriesAreIgnored(): void
    {
        $request = $this->requestWith('10.0.0.1', '203.0.113.5');

        self::assertSame(
            '10.0.0.1',
            FormValues::clientIp($request, ['not-an-ip', '10.0.0.0/99', '999.0.0.0/8', '']),
        );
    }

    public function testHttpSupportInstanceUsesProvider(): void
    {
        $request = $this->requestWith('10.0.0.1', '203.0.113.5');

        $trusted = $this->httpSupport(static fn (): array => ['10.0.0.1']);
        self::assertSame('203.0.113.5', $trusted->clientIp($request));

        $unconfigured = $this->httpSupport(null);
        self::assertSame('10.0.0.1', $unconfigured->clientIp($request));
    }

    public function testTurnstileReceivesResolvedClientIpBehindTrustedProxy(): void
    {
        $verifier = new class () implements TurnstileVerifierInterface {
            public ?string $remoteIp = null;

            public function verify(
                string $token,
                ?string $remoteIp = null,
                ?string $expectedAction = null,
                ?string $idempotencyKey = null,
            ): TurnstileVerificationResult {
                $this->remoteIp = $remoteIp;

                return TurnstileVerificationResult::succeeded('example.com', null);
            }
        };

        $csrf = new CsrfService(static fn (): string => 'test-app-key');
        $http = $this->httpSupport(static fn (): array => ['10.0.0.1'], $csrf, $verifier);
        $token = $csrf->issuePreAuthToken();
        $values = ['_csrf' => $token, 'cf-turnstile-response' => 'widget-token'];
        $request = $this->requestWith('10.0.0.1', '203.0.113.5')
            ->withCookieParams([CsrfService::COOKIE_NAME => $csrf->preAuthCookieValue($token)]);

        $failure = $http->requireCsrfAndTurnstile($request, (new ResponseFactory())->createResponse(), $values, 'login');

        self::assertNull($failure);
        self::assertSame('203.0.113.5', $verifier->remoteIp);
    }

    /**
     * @return array<string, array{0: ?string, 1: string}>
     */
    public static function safeReturnCandidates(): array
    {
        $atLimit = '/' . str_repeat('a', 2047);

        return [
            'local path' => ['/profile/security-activity', '/profile/security-activity'],
            'root' => ['/', '/'],
            'query string' => ['/characters?tab=armory', '/characters?tab=armory'],
            'at length limit' => [$atLimit, $atLimit],
            'protocol-relative' => ['//evil.example/phish', '/'],
            'backslash second char' => ["/\\evil.example", '/'],
            'backslash inside' => ['/foo\\bar', '/'],
            'absolute url' => ['https://evil.example/phish', '/'],
            'scheme inside path' => ['/path://evil.example', '/'],
            'relative path' => ['relative/path', '/'],
            'empty' => ['', '/'],
            'null' => [null, '/'],
            'newline' => ["/foo\nbar", '/'],
            'crlf injection' => ["/foo\r\nLocation: https://evil.example", '/'],
            'over length limit' => ['/' . str_repeat('a', 2048), '/'],
        ];
    }

    #[DataProvider('safeReturnCandidates')]
    public function testSafeReturnPath(?string $candidate, string $expected): void
    {
        self::assertSame($expected, FormValues::safeReturnPath($candidate));
        self::assertSame($expected, HttpSupport::safeReturnPath($candidate));
    }

    public function testLoginWithSafeReturnRedirectsAndSetsCookies(): void
    {
        $app = $this->makeApp();
        $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');

        $response = $this->post($app, '/auth/login', [
            'username' => 'PlayerOne',
            'password' => 'correct-horse',
            'cf-turnstile-response' => 'widget-token',
            'return' => '/profile/security-activity',
        ]);

        // No CMS account repository is wired here, so the session is
        // not claim restricted and the safe return path is honoured.
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/profile/security-activity', $response->getHeaderLine('Location'));
        self::assertStringContainsString('__Host-wow-session=', $response->getHeaderLine('Set-Cookie'));
        self::assertSame(1, $this->sessionRepository->count());
    }

    public function testLoginWithUnsafeReturnRedirectsToDefault(): void
    {
        $app = $this->makeApp();
        $this->accounts->addAccount(42, 'PlayerOne', 'correct-horse');

        $response = $this->post($app, '/auth/login', [
            'username' => 'PlayerOne',
            'password' => 'correct-horse',
            'cf-turnstile-response' => 'widget-token',
            'return' => '//evil.example/phish',
        ]);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/', $response->getHeaderLine('Location'));
        self::assertStringContainsString('__Host-wow-session=', $response->getHeaderLine('Set-Cookie'));
    }

    private function requestWith(string $remoteAddr, ?string $forwardedFor = null, ?string $realIp = null): ServerRequestInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest(
            'GET',
            'https://wow.example.com/auth/login',
            ['REMOTE_ADDR' => $remoteAddr],
        );
        if ($forwardedFor !== null) {
            $request = $request->withHeader('X-Forwarded-For', $forwardedFor);
        }
        if ($realIp !== null) {
            $request = $request->withHeader('X-Real-IP', $realIp);
        }

        return $request;
    }

    /**
     * @param null|Closure(): list<string> $trustedProxiesProvider
     */
    private function httpSupport(
        ?Closure $trustedProxiesProvider,
        ?CsrfService $csrf = null,
        ?TurnstileVerifierInterface $turnstile = null,
        ?RateLimiterInterface $rateLimiter = null,
    ): HttpSupport {
        $csrf ??= new CsrfService(static fn (): string => 'test-app-key');
        $sessions = new SessionService(
            new InMemorySessionRepository(),
            fn (): DateTimeImmutable => $this->now,
        );

        return new HttpSupport(
            $csrf,
            $sessions,
            $turnstile ?? new FakeTurnstile(true),
            $rateLimiter,
            $trustedProxiesProvider,
        );
    }
}
