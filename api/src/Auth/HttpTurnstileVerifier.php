<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth;

use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Turnstile siteverify over an injected HTTP transport.
 *
 * The verifier builds the form-encoded POST to Cloudflare's
 * siteverify endpoint and hands it to the transport callable,
 * which returns the HTTP status and body. Tests inject a fake
 * transport, so no test ever calls the network; production wiring
 * supplies a stream or cURL transport that honours the timeout
 * passed here.
 *
 * Fail-closed throughout (architecture report section 3.5): a
 * missing token, a missing secret, a transport error, a non-200
 * status, malformed JSON, success !== true, a hostname mismatch,
 * or an action mismatch are all failed verifications. The token
 * and secret never appear in the result.
 */
final class HttpTurnstileVerifier implements TurnstileVerifierInterface
{
    public const string SITEVERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
    public const int DEFAULT_TIMEOUT_SECONDS = 5;

    /**
     * @var Closure(): string
     */
    private readonly Closure $secretKeyProvider;

    /**
     * @var Closure(string, array<string, string>, int): array{status: int, body: string}
     */
    private readonly Closure $transport;

    /**
     * @param Closure(): string                                                         $secretKeyProvider
     * @param Closure(string, array<string, string>, int): array{status: int, body: string} $transport  POSTs the fields form-encoded to the URL within the timeout
     * @param string                                                                    $expectedHostname  Hostname expected in the siteverify response. Deployments pass the hostname from configuration (`TURNSTILE_EXPECTED_HOSTNAME` env, wired in `index.php`); an empty string disables the hostname check.
     * @param int                                                                       $timeoutSeconds    Timeout for the siteverify request, in seconds
     */
    public function __construct(
        Closure $secretKeyProvider,
        Closure $transport,
        private readonly string $expectedHostname = '',
        private readonly int $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
    ) {
        if ($this->timeoutSeconds < 1) {
            throw new InvalidArgumentException('Turnstile timeout must be at least 1 second.');
        }

        $this->secretKeyProvider = $secretKeyProvider;
        $this->transport = $transport;
    }

    public function verify(
        string $token,
        ?string $remoteIp = null,
        ?string $expectedAction = null,
        ?string $idempotencyKey = null,
    ): TurnstileVerificationResult {
        if ($token === '') {
            return TurnstileVerificationResult::failure(['missing-input-response']);
        }

        $secret = ($this->secretKeyProvider)();
        if ($secret === '') {
            return TurnstileVerificationResult::failure(['missing-secret']);
        }

        $fields = self::buildRequestFields($secret, $token, $remoteIp, $idempotencyKey);
        unset($secret);

        return $this->runSiteverify($fields, $expectedAction);
    }

    /**
     * @return array<string, string>
     */
    private static function buildRequestFields(
        string $secret,
        string $token,
        ?string $remoteIp,
        ?string $idempotencyKey,
    ): array {
        $fields = [
            'secret' => $secret,
            'response' => $token,
        ];
        if ($remoteIp !== null && $remoteIp !== '') {
            $fields['remoteip'] = $remoteIp;
        }

        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $fields['idempotency_key'] = $idempotencyKey;
        }

        return $fields;
    }

    /**
     * @param array<string, string> $fields
     */
    private function runSiteverify(array $fields, ?string $expectedAction): TurnstileVerificationResult
    {
        $responseOrFailure = $this->callTransport($fields);
        unset($fields);
        if ($responseOrFailure instanceof TurnstileVerificationResult) {
            return $responseOrFailure;
        }

        $decodedOrFailure = TurnstileSiteverifyResponse::decode($responseOrFailure);
        if ($decodedOrFailure instanceof TurnstileVerificationResult) {
            return $decodedOrFailure;
        }

        $result = TurnstileSiteverifyResponse::evaluate(
            $decodedOrFailure,
            $this->expectedHostname,
            $expectedAction,
        );
        if (!$result->success) {
            // Cloudflare's public machine codes only: never the token
            // or the secret. A bare "verification failed" page cannot
            // be diagnosed without this.
            error_log(
                'nadeshiko-cms: turnstile rejected (codes='
                . implode(',', $result->errorCodes)
                . '; hostname=' . ($result->hostname ?? '-')
                . '; action=' . ($result->action ?? '-') . ')',
            );
        }

        return $result;
    }

    /**
     * @param array<string, string> $fields
     * @return array{status: int, body: string}|TurnstileVerificationResult
     */
    private function callTransport(array $fields): array|TurnstileVerificationResult
    {
        try {
            return ($this->transport)(self::SITEVERIFY_URL, $fields, $this->timeoutSeconds);
        } catch (Throwable) {
            return TurnstileVerificationResult::failure(['transport-error']);
        } finally {
            unset($fields);
        }
    }

    /**
     * Production transport: a form-encoded POST over PHP streams.
     *
     * @return Closure(string, array<string, string>, int): array{status: int, body: string}
     */
    public static function streamTransport(): Closure
    {
        return TurnstileSiteverifyTransport::streamTransport();
    }
}
