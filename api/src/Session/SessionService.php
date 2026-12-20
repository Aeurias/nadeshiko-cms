<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Session;

use App\Auth\TokenService;
use Closure;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Opaque server-side sessions, never JWT.
 *
 * The browser holds one __Host- cookie whose value is a 32-byte random
 * token shown once; the database holds only its SHA-256 hash, so a
 * session can be revoked instantly and totally (password change,
 * reset, web ban) with no signing key to leak or rotate. Lifetimes
 * come from api/.env.example: a 30-minute idle expiry that slides on
 * activity, an absolute 2-hour cap, and a 1-year absolute cap only
 * when the user ticks Remember me. Sliding renewal on touch() moves
 * the idle expiry but never past the absolute one, and regeneration
 * preserves the original absolute expiry so rotating a token on
 * login cannot extend a session's life.
 */
final class SessionService
{
    public const string COOKIE_NAME = SessionCookieParameters::COOKIE_NAME;
    public const string COOKIE_PATH = SessionCookieParameters::COOKIE_PATH;
    public const string COOKIE_SAME_SITE = SessionCookieParameters::COOKIE_SAME_SITE;
    public const int IDLE_TIMEOUT_SECONDS = 1800;
    public const int ABSOLUTE_TIMEOUT_SECONDS = 7200;
    public const int REMEMBER_TIMEOUT_SECONDS = 31536000;

    /**
     * @var Closure(): DateTimeImmutable
     */
    private readonly Closure $clock;

    private readonly TokenService $tokens;

    private readonly SessionCookieParameters $cookies;

    private readonly SessionExpiry $expiry;

    /**
     * Memoises reads for one request: writes clear the entry so a
     * caller never sees a stale row.
     *
     * @var array<string, ?SessionRecord>
     */
    private array $cachedRecords = [];

    /**
     * @param null|Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private readonly SessionRepositoryInterface $repository,
        ?Closure $clock = null,
        ?TokenService $tokens = null,
        private readonly ?int $idleTimeoutSeconds = null,
        private readonly ?int $absoluteTimeoutSeconds = null,
    ) {
        $this->clock = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable();
        $this->tokens = $tokens ?? new TokenService($this->clock);
        $this->cookies = new SessionCookieParameters();
        $this->expiry = new SessionExpiry(
            $this->idleTimeoutSeconds ?? self::IDLE_TIMEOUT_SECONDS,
            $this->absoluteTimeoutSeconds ?? self::ABSOLUTE_TIMEOUT_SECONDS,
        );
    }

    public function create(
        int $accountId,
        string $authMethod,
        bool $remember = false,
        string $ipAddress = '',
        string $userAgent = '',
        bool $claimRestricted = false,
    ): CreatedSession {
        if ($accountId < 1) {
            throw new InvalidArgumentException('Session account id must be positive.');
        }

        if ($authMethod === '') {
            throw new InvalidArgumentException('Session auth method must not be empty.');
        }

        $now = $this->now();
        $rawToken = $this->tokens->generateRawToken();
        $rawCsrfToken = $this->tokens->generateRawToken();
        $absoluteSeconds = $remember ? self::REMEMBER_TIMEOUT_SECONDS : $this->expiry->absoluteTimeoutSeconds();

        $record = new SessionRecord(
            tokenHash: $this->tokens->hash($rawToken),
            accountId: $accountId,
            authMethod: $authMethod,
            csrfTokenHash: $this->tokens->hash($rawCsrfToken),
            createdAt: $now,
            lastActivityAt: $now,
            idleExpiresAt: $this->expiry->addSeconds($now, $this->expiry->idleTimeoutSeconds()),
            absoluteExpiresAt: $this->expiry->addSeconds($now, $absoluteSeconds),
            ipAddress: $ipAddress === '' ? null : $ipAddress,
            userAgent: self::normaliseUserAgent($userAgent),
            claimRestricted: $claimRestricted,
        );

        $this->repository->create($record);

        return new CreatedSession($rawToken, $record, $rawCsrfToken);
    }

    public function find(string $rawToken): ?SessionRecord
    {
        if ($rawToken === '') {
            return null;
        }

        $tokenHash = $this->tokens->hash($rawToken);
        if (!array_key_exists($tokenHash, $this->cachedRecords)) {
            $this->cachedRecords[$tokenHash] = $this->repository->findByTokenHash($tokenHash);
        }

        $record = $this->cachedRecords[$tokenHash];
        if ($record === null) {
            return null;
        }

        if ($record->isExpiredAt($this->now())) {
            $this->repository->deleteByTokenHash($record->tokenHash);
            unset($this->cachedRecords[$tokenHash]);

            return null;
        }

        return $record;
    }

    public function touch(string $rawToken): ?SessionRecord
    {
        $record = $this->find($rawToken);
        if ($record === null) {
            return null;
        }

        $now = $this->now();
        $idleExpiresAt = $this->expiry->idleExpiry($now, $record->absoluteExpiresAt);

        $touched = $this->repository->touchSession($record->tokenHash, $idleExpiresAt, $now);
        unset($this->cachedRecords[$record->tokenHash]);

        if (!$touched) {
            return null;
        }

        return $record->withActivity($now, $idleExpiresAt);
    }

    public function clearClaimRestriction(string $tokenHash): ?SessionRecord
    {
        $this->repository->setClaimRestricted($tokenHash, false);
        unset($this->cachedRecords[$tokenHash]);

        return $this->repository->findByTokenHash($tokenHash);
    }

    public function regenerate(string $rawToken): ?CreatedSession
    {
        $record = $this->find($rawToken);
        if ($record === null) {
            return null;
        }

        $now = $this->now();
        $idleExpiresAt = $this->expiry->idleExpiry($now, $record->absoluteExpiresAt);

        $newRawToken = $this->tokens->generateRawToken();
        $newRawCsrfToken = $this->tokens->generateRawToken();

        $newRecord = new SessionRecord(
            tokenHash: $this->tokens->hash($newRawToken),
            accountId: $record->accountId,
            authMethod: $record->authMethod,
            csrfTokenHash: $this->tokens->hash($newRawCsrfToken),
            createdAt: $record->createdAt,
            lastActivityAt: $now,
            idleExpiresAt: $idleExpiresAt,
            absoluteExpiresAt: $record->absoluteExpiresAt,
            stepUpAt: $record->stepUpAt,
            ipAddress: $record->ipAddress,
            userAgent: $record->userAgent,
            claimRestricted: $record->claimRestricted,
        );

        $this->repository->replaceSession($newRecord, $record->tokenHash);
        unset($this->cachedRecords[$record->tokenHash]);

        return new CreatedSession($newRawToken, $newRecord, $newRawCsrfToken);
    }

    public function rotateCsrfToken(string $rawToken): ?string
    {
        $record = $this->find($rawToken);
        if ($record === null) {
            return null;
        }

        $newRawCsrfToken = $this->tokens->generateRawToken();
        $this->repository->update($record->withCsrfTokenHash($this->tokens->hash($newRawCsrfToken)));
        unset($this->cachedRecords[$record->tokenHash]);

        return $newRawCsrfToken;
    }

    public function markStepUp(string $rawToken): ?SessionRecord
    {
        $record = $this->find($rawToken);
        if ($record === null) {
            return null;
        }

        $updated = $record->withStepUpAt($this->now());
        $this->repository->update($updated);
        unset($this->cachedRecords[$record->tokenHash]);

        return $updated;
    }

    public function destroy(string $rawToken): void
    {
        if ($rawToken === '') {
            return;
        }

        $tokenHash = $this->tokens->hash($rawToken);
        $this->repository->deleteByTokenHash($tokenHash);
        unset($this->cachedRecords[$tokenHash]);
    }

    public function destroyAllForAccount(int $accountId, ?string $exceptRawToken = null): void
    {
        $exceptTokenHash = $exceptRawToken === null || $exceptRawToken === ''
            ? null
            : $this->tokens->hash($exceptRawToken);

        $this->repository->deleteAllForAccount($accountId, $exceptTokenHash);
        $this->cachedRecords = [];
    }

    /**
     * Delete every session expired at the current clock time,
     * by idle or absolute expiry.
     *
     * @return int number of sessions deleted
     */
    public function purgeExpired(): int
    {
        return $this->repository->deleteExpired($this->now());
    }

    /**
     * @return array{name: string, value: string, expires: int, path: string, domain: null, secure: true, httponly: true, samesite: string}
     */
    public function cookieParametersFor(string $rawToken, SessionRecord $record): array
    {
        return $this->cookies->forToken($rawToken, $record);
    }

    /**
     * @return array{name: string, value: string, expires: int, path: string, domain: null, secure: true, httponly: true, samesite: string}
     */
    public function expiredCookieParameters(): array
    {
        return $this->cookies->expired();
    }

    private static function normaliseUserAgent(string $userAgent): ?string
    {
        if ($userAgent === '' || !mb_check_encoding($userAgent, 'UTF-8')) {
            return null;
        }

        return mb_substr($userAgent, 0, 255, 'UTF-8');
    }

    private function now(): DateTimeImmutable
    {
        return ($this->clock)();
    }
}
