<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\App\Http\Support\CsrfGate;
use App\App\Http\Support\FormValues;
use App\App\Http\Support\RateLimitGate;
use App\App\Http\Support\TurnstileGate;
use App\Auth\CredentialShapeViolation;
use App\Auth\TurnstileVerifierInterface;
use App\RateLimit\RateLimitDecision;
use App\RateLimit\RateLimiterInterface;
use App\Session\CsrfService;
use App\Session\SessionRecord;
use App\Session\SessionService;
use BadMethodCallException;
use Closure;
use DateTimeImmutable;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Shared HTTP plumbing for the auth handlers: one CSRF and Turnstile
 * gate implementation, so no flow drifts in gate order (CSRF first).
 *
 * Delegating facade over the single-purpose gates in Support/:
 * CsrfGate, TurnstileGate, RateLimitGate and FormValues. Every
 * public signature here is unchanged, so handlers call this class
 * exactly as before. jsonResponse and the cookie header builders
 * stay here: every handler answers through them directly.
 *
 * Client IP resolution honours the trusted proxies from the
 * injected provider; with no provider it is REMOTE_ADDR only.
 */
final class HttpSupport
{
    private readonly CsrfGate $csrfGate;

    private readonly TurnstileGate $turnstileGate;

    private readonly RateLimitGate $rateLimitGate;

    private readonly FormValues $formValues;

    /**
     * @param null|Closure(): list<string> $trustedProxiesProvider exact proxy IPs or IPv4 CIDRs allowed to set X-Forwarded-For; null trusts no proxy
     */
    public function __construct(
        CsrfService $csrf,
        private readonly SessionService $sessions,
        TurnstileVerifierInterface $turnstile,
        ?RateLimiterInterface $rateLimiter = null,
        private readonly ?Closure $trustedProxiesProvider = null,
    ) {
        $this->csrfGate = new CsrfGate($csrf, $sessions);
        $this->turnstileGate = new TurnstileGate($turnstile);
        $this->rateLimitGate = new RateLimitGate($rateLimiter);
        $this->formValues = new FormValues();
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function jsonResponse(ResponseInterface $response, int $status, array $payload): ResponseInterface
    {
        $response->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR));

        return $response
            ->withStatus($status)
            ->withHeader('Content-Type', 'application/json');
    }

    /**
     * @param array{name: string, value: string, expires: int, path: string, domain: null, secure: true, httponly: true, samesite: string} $parameters
     */
    public static function cookieHeader(array $parameters): string
    {
        $expires = (new DateTimeImmutable('@' . $parameters['expires']))
            ->format('D, d M Y H:i:s') . ' GMT';
        $parts = [
            $parameters['name'] . '=' . $parameters['value'],
            'Expires=' . $expires,
            'Path=' . $parameters['path'],
            'Secure',
            'HttpOnly',
            'SameSite=' . $parameters['samesite'],
        ];

        return implode('; ', $parts);
    }

    public static function preAuthCookieHeader(string $value): string
    {
        return CsrfService::COOKIE_NAME . '=' . $value
            . '; Path=' . CsrfService::COOKIE_PATH
            . '; Secure; HttpOnly; SameSite=Lax';
    }

    public static function expiredPreAuthCookieHeader(): string
    {
        return CsrfService::COOKIE_NAME . '='
            . '; Expires=Thu, 01 Jan 1970 00:00:00 GMT'
            . '; Path=' . CsrfService::COOKIE_PATH
            . '; Secure; HttpOnly; SameSite=Lax';
    }

    /**
     * @param array<string, mixed> $values
     */
    public static function stringValue(array $values, string $key): string
    {
        return FormValues::stringValue($values, $key);
    }

    /**
     * @param list<CredentialShapeViolation> $violations
     * @return list<string>
     */
    public static function violationCodes(array $violations): array
    {
        return FormValues::violationCodes($violations);
    }

    /**
     * Client IP resolved through the trusted-proxy provider: with
     * no provider (or an empty list) this is REMOTE_ADDR only.
     */
    public function clientIp(ServerRequestInterface $request): string
    {
        $trustedProxies = $this->trustedProxiesProvider === null ? [] : ($this->trustedProxiesProvider)();

        return FormValues::clientIp($request, $trustedProxies);
    }

    public static function safeReturnPath(?string $candidate): string
    {
        return FormValues::safeReturnPath($candidate);
    }

    /**
     * Rate-limit IP identifier: an absent client IP falls into one
     * shared unknown bucket, never a silent allow.
     */
    public static function rateLimitIpIdentifier(string $clientIp): string
    {
        return RateLimitGate::rateLimitIpIdentifier($clientIp);
    }

    public static function userAgent(ServerRequestInterface $request): string
    {
        return FormValues::userAgent($request);
    }

    /**
     * Rate-limit account identifier: email-shaped values are trimmed
     * and lowercased, usernames use the handlers' canonical form.
     */
    public static function rateLimitAccountIdentifier(string $rawIdentifier): string
    {
        return RateLimitGate::rateLimitAccountIdentifier($rawIdentifier);
    }

    public function checkRateLimit(string $scope, string $identifier): RateLimitDecision
    {
        return $this->rateLimitGate->checkRateLimit($scope, $identifier);
    }

    public function recordRateLimitFailure(string $scope, string $identifier): void
    {
        $this->rateLimitGate->recordRateLimitFailure($scope, $identifier);
    }

    public function recordRateLimitSuccess(string $scope, string $identifier): void
    {
        $this->rateLimitGate->recordRateLimitSuccess($scope, $identifier);
    }

    public static function rateLimitedResponse(ResponseInterface $response, int $retryAfterSeconds): ResponseInterface
    {
        return RateLimitGate::rateLimitedResponse($response, $retryAfterSeconds);
    }

    /**
     * @return array<string, mixed>
     */
    public function formValues(ServerRequestInterface $request): array
    {
        return $this->formValues->formValues($request);
    }

    /**
     * Returns a 400 response when CSRF fails, otherwise null: a live
     * session token must match its hash, else the pre-auth pair must.
     *
     * @param array<string, mixed> $values
     */
    public function requireCsrf(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $values,
    ): ?ResponseInterface {
        return $this->csrfGate->requireCsrf($request, $response, $values);
    }

    /**
     * Returns a failure response when a gate fails, otherwise null.
     * CSRF runs before Turnstile, before any repository call.
     *
     * @param array<string, mixed> $values
     */
    public function requireCsrfAndTurnstile(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $values,
        ?string $turnstileAction = null,
    ): ?ResponseInterface {
        $csrfFailure = $this->csrfGate->requireCsrf($request, $response, $values);
        if ($csrfFailure !== null) {
            return $csrfFailure;
        }

        if (!$this->turnstileGate->turnstilePassed($request, $values, $turnstileAction, $this->clientIp($request))) {
            return self::jsonResponse($response, 400, ['error' => 'verification_failed']);
        }

        return null;
    }

    /**
     * Returns a 403 response when the session was minted before the
     * CMS email claim was verified, otherwise null.
     *
     * Profile pages are refused outright for a restricted session by
     * ProfileSessionResolver, but the account-action handlers resolve
     * their session directly, so they call this gate right after that
     * resolution and before any repository call or step-up check.
     */
    public static function requireVerifiedClaim(SessionRecord $record): ?ResponseInterface
    {
        if (!$record->claimRestricted) {
            return null;
        }

        return self::jsonResponse(
            (new ResponseFactory())->createResponse(),
            403,
            ['error' => 'claim_required'],
        );
    }

    /**
     * @param array<string, mixed> $values
     */
    public function confirmationMismatch(array $values, string $password): bool
    {
        return $this->formValues->confirmationMismatch($values, $password);
    }

    public function sessionTokenFromRequest(ServerRequestInterface $request): string
    {
        return $this->csrfGate->sessionTokenFromRequest($request);
    }

    public function sessionCsrfTokenFromRequest(ServerRequestInterface $request): string
    {
        return $this->csrfGate->sessionCsrfTokenFromRequest($request);
    }

    /**
     * The live session's CSRF token, or '' when the request carries
     * no valid session. Pages render this token when it is non-empty
     * so their posts pass the session-exclusive CSRF gate.
     */
    public function liveSessionCsrfToken(ServerRequestInterface $request): string
    {
        $sessionToken = $this->sessionTokenFromRequest($request);
        if ($sessionToken === '' || $this->sessions->find($sessionToken) === null) {
            return '';
        }

        return $this->sessionCsrfTokenFromRequest($request);
    }
}
