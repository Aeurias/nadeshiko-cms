<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth;

use App\Auth\HttpTurnstileVerifier;
use App\Auth\TurnstileSiteverifyTransport;
use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TurnstileVerifierTest extends TestCase
{
    private string $errorLogFile = '';

    private string|false $previousErrorLog = false;

    protected function setUp(): void
    {
        // The verifier logs Cloudflare's public rejection codes with
        // error_log, which would otherwise reach STDERR and abort
        // mutation runs, so the log goes to a temp file here.
        $this->errorLogFile = (string) tempnam(sys_get_temp_dir(), 'turnstile-log-');
        $this->previousErrorLog = ini_set('error_log', $this->errorLogFile);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousErrorLog === false ? '' : $this->previousErrorLog);
        @unlink($this->errorLogFile);
    }

    /**
     * @param Closure(string, array<string, string>, int): array{status: int, body: string} $transport
     */
    private function verifierWithTransport(Closure $transport): HttpTurnstileVerifier
    {
        return new HttpTurnstileVerifier(static fn (): string => 'test-secret', $transport, 'wow.example.com');
    }

    /**
     * @param array<string, mixed> $payload
     * @return Closure(string, array<string, string>, int): array{status: int, body: string}
     */
    private function jsonTransport(array $payload, ?int &$capturedTimeout = null): Closure
    {
        return static function (string $url, array $fields, int $timeoutSeconds) use ($payload, &$capturedTimeout): array {
            $capturedTimeout = $timeoutSeconds;

            return [
                'status' => 200,
                'body' => json_encode($payload, JSON_THROW_ON_ERROR),
            ];
        };
    }

    public function testSuccessfulVerificationRequiresTrueAndMatchingHostname(): void
    {
        $verifier = $this->verifierWithTransport($this->jsonTransport([
            'success' => true,
            'hostname' => 'wow.example.com',
            'action' => 'login',
        ]));

        $result = $verifier->verify('token-value', '203.0.113.10', 'login', 'idem-1');

        self::assertTrue($result->success);
        self::assertSame('wow.example.com', $result->hostname);
        self::assertSame('login', $result->action);
        self::assertSame([], $result->errorCodes);
    }

    public function testTransportReceivesSiteverifyFieldsAndTimeout(): void
    {
        $capturedUrl = null;
        $capturedFields = null;
        $capturedTimeout = null;
        $transport = static function (string $url, array $fields, int $timeoutSeconds) use (
            &$capturedUrl,
            &$capturedFields,
            &$capturedTimeout,
        ): array {
            $capturedUrl = $url;
            $capturedFields = $fields;
            $capturedTimeout = $timeoutSeconds;

            return [
                'status' => 200,
                'body' => json_encode([
                    'success' => true,
                    'hostname' => 'wow.example.com',
                ], JSON_THROW_ON_ERROR),
            ];
        };

        $this->verifierWithTransport($transport)->verify('token-value', '203.0.113.10', null, 'idem-1');

        self::assertSame(HttpTurnstileVerifier::SITEVERIFY_URL, $capturedUrl);
        self::assertSame(
            [
                'secret' => 'test-secret',
                'response' => 'token-value',
                'remoteip' => '203.0.113.10',
                'idempotency_key' => 'idem-1',
            ],
            $capturedFields,
        );
        self::assertSame(5, $capturedTimeout);
    }

    public function testNullAndEmptyOptionalFieldsAreOmitted(): void
    {
        $capturedFields = [];
        $transport = static function (string $url, array $fields, int $timeoutSeconds) use (&$capturedFields): array {
            $capturedFields[] = $fields;

            return [
                'status' => 200,
                'body' => json_encode([
                    'success' => true,
                    'hostname' => 'wow.example.com',
                ], JSON_THROW_ON_ERROR),
            ];
        };
        $verifier = $this->verifierWithTransport($transport);

        self::assertTrue($verifier->verify('token-value')->success);
        self::assertTrue($verifier->verify('token-value', '', null, '')->success);
        $expected = ['secret' => 'test-secret', 'response' => 'token-value'];
        self::assertSame($expected, $capturedFields[0]);
        self::assertSame($expected, $capturedFields[1]);
    }

    public function testEmptyTokenFailsWithoutCallingTransport(): void
    {
        $calls = 0;
        $transport = static function (string $url, array $fields, int $timeoutSeconds) use (&$calls): array {
            $calls++;

            return ['status' => 200, 'body' => '{}'];
        };

        $result = $this->verifierWithTransport($transport)->verify('');

        self::assertFalse($result->success);
        self::assertSame(['missing-input-response'], $result->errorCodes);
        self::assertSame(0, $calls);
    }

    public function testEmptySecretFailsWithoutCallingTransport(): void
    {
        $calls = 0;
        $transport = static function (string $url, array $fields, int $timeoutSeconds) use (&$calls): array {
            $calls++;

            return ['status' => 200, 'body' => '{}'];
        };
        $verifier = new HttpTurnstileVerifier(static fn (): string => '', $transport);

        $result = $verifier->verify('token-value');

        self::assertFalse($result->success);
        self::assertSame(['missing-secret'], $result->errorCodes);
        self::assertSame(0, $calls);
    }

    public function testTransportExceptionFailsClosed(): void
    {
        $transport = static function (string $url, array $fields, int $timeoutSeconds): array {
            throw new RuntimeException('network down');
        };

        $result = $this->verifierWithTransport($transport)->verify('token-value');

        self::assertFalse($result->success);
        self::assertSame(['transport-error'], $result->errorCodes);
    }

    public function testNon200StatusFailsClosed(): void
    {
        $transport = static fn (string $url, array $fields, int $timeoutSeconds): array => [
            'status' => 500,
            'body' => 'server error',
        ];

        $result = $this->verifierWithTransport($transport)->verify('token-value');

        self::assertFalse($result->success);
        self::assertSame(['http-error'], $result->errorCodes);
    }

    public function testMalformedJsonFailsClosed(): void
    {
        $transport = static fn (string $url, array $fields, int $timeoutSeconds): array => [
            'status' => 200,
            'body' => 'not json',
        ];

        $result = $this->verifierWithTransport($transport)->verify('token-value');

        self::assertFalse($result->success);
        self::assertSame(['invalid-json'], $result->errorCodes);
    }

    public function testUnsuccessfulSiteverifyFailsWithItsErrorCodes(): void
    {
        $verifier = $this->verifierWithTransport($this->jsonTransport([
            'success' => false,
            'error-codes' => ['invalid-input-response'],
        ]));

        $result = $verifier->verify('token-value');

        self::assertFalse($result->success);
        self::assertSame(['invalid-input-response'], $result->errorCodes);
    }

    public function testHostnameMismatchFails(): void
    {
        $verifier = $this->verifierWithTransport($this->jsonTransport([
            'success' => true,
            'hostname' => 'other.example',
        ]));

        $result = $verifier->verify('token-value');

        self::assertFalse($result->success);
        self::assertSame(['hostname-mismatch'], $result->errorCodes);
        $this->assertLoggedMessage(
            'nadeshiko-cms: turnstile rejected (codes=hostname-mismatch; hostname=other.example; action=-)',
        );
    }

    public function testEmptyExpectedHostnameAcceptsAnyHostname(): void
    {
        $verifier = new HttpTurnstileVerifier(
            static fn (): string => 'test-secret',
            $this->jsonTransport([
                'success' => true,
                'hostname' => 'anything.example.com',
            ]),
            '',
        );

        $result = $verifier->verify('token-value');

        self::assertTrue($result->success);
        self::assertSame('anything.example.com', $result->hostname);
        self::assertSame([], $result->errorCodes);
    }

    public function testActionMismatchFailsWhenActionExpected(): void
    {
        $verifier = $this->verifierWithTransport($this->jsonTransport([
            'success' => true,
            'hostname' => 'wow.example.com',
            'action' => 'register',
        ]));

        $result = $verifier->verify('token-value', null, 'login');

        self::assertFalse($result->success);
        self::assertSame(['action-mismatch'], $result->errorCodes);
        $this->assertLoggedMessage(
            'nadeshiko-cms: turnstile rejected (codes=action-mismatch; hostname=wow.example.com; action=register)',
        );
    }

    public function testInvalidTimeoutIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new HttpTurnstileVerifier(
            static fn (): string => 'test-secret',
            static fn (string $url, array $fields, int $timeoutSeconds): array => [
                'status' => 200,
                'body' => '{}',
            ],
            'wow.example.com',
            0,
        );
    }

    public function testMinimumTimeoutIsAcceptedAndForwarded(): void
    {
        $capturedTimeout = null;
        $verifier = new HttpTurnstileVerifier(
            static fn (): string => 'test-secret',
            $this->jsonTransport([
                'success' => true,
                'hostname' => 'wow.example.com',
            ], $capturedTimeout),
            'wow.example.com',
            1,
        );

        self::assertTrue($verifier->verify('token-value')->success);
        self::assertSame(1, $capturedTimeout);
    }

    public function testStreamTransportFactoryReturnsCallableWithoutCallingNetwork(): void
    {
        $transport = HttpTurnstileVerifier::streamTransport();

        $method = new \ReflectionFunction($transport);
        self::assertSame(3, $method->getNumberOfParameters());
    }

    public function testStreamTransportStatusComesFromTheResponseHeaders(): void
    {
        $statusFromHeaders = new \ReflectionMethod(TurnstileSiteverifyTransport::class, 'statusFromResponseHeaders');

        self::assertSame(200, $statusFromHeaders->invoke(null, ['HTTP/1.1 200 OK']));
        self::assertSame(404, $statusFromHeaders->invoke(null, ['HTTP/2 404']));
        self::assertSame(500, $statusFromHeaders->invoke(null, [
            'HTTP/1.1 302 Found',
            'Location: https://example.test/',
            'HTTP/1.1 500 Internal Server Error',
            'Content-Type: text/html',
        ]));
        self::assertSame(0, $statusFromHeaders->invoke(null, []));
        self::assertSame(0, $statusFromHeaders->invoke(null, ['Content-Type: text/html']));
    }

    public function testHtmlErrorBodyFailsAsHttpErrorWhenTheRealStatusIsKept(): void
    {
        $statusFromHeaders = new \ReflectionMethod(TurnstileSiteverifyTransport::class, 'statusFromResponseHeaders');
        $transport = static fn (string $url, array $fields, int $timeoutSeconds): array => [
            'status' => $statusFromHeaders->invoke(null, ['HTTP/1.1 500 Internal Server Error']),
            'body' => '<html><body>server error</body></html>',
        ];

        $result = $this->verifierWithTransport($transport)->verify('token-value');

        self::assertFalse($result->success);
        self::assertSame(['http-error'], $result->errorCodes);
    }

    private function assertLoggedMessage(string $message): void
    {
        self::assertMatchesRegularExpression(
            '/^\[[^\]]+\] ' . preg_quote($message, '/') . '$/',
            trim((string) file_get_contents($this->errorLogFile)),
        );
    }
}
