<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App\Support;

use App\App\Http\AuthPageRenderer;
use App\App\Http\EmailChangeHandler;
use App\App\Http\HttpSupport;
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

/**
 * In-memory game accounts for handler tests.
 */
final class EmailChangeFakeAccountRepository implements AccountRepositoryInterface
{
    /** @var array<string, GameAccountRecord> */
    public array $byUsername = [];

    /** @var array<int, GameAccountRecord> */
    public array $byId = [];

    /** @var array<int, string> */
    public array $emailsById = [];

    public function findByUsername(string $canonicalUsername): ?GameAccountRecord
    {
        return $this->byUsername[$canonicalUsername] ?? null;
    }

    public function findById(int $accountId): ?GameAccountRecord
    {
        return $this->byId[$accountId] ?? null;
    }

    public function createAccount(string $username, string $salt, string $verifier): int
    {
        $accountId = 1000 + count($this->byUsername) + 1;
        $record = new GameAccountRecord($accountId, $username, $salt, $verifier);
        $this->byUsername[$username] = $record;
        $this->byId[$accountId] = $record;

        return $accountId;
    }

    public function saveVerifierIfUnchanged(
        int $accountId,
        string $expectedSalt,
        string $expectedVerifier,
        string $salt,
        string $verifier,
    ): bool {
        foreach ($this->byUsername as $record) {
            if ($record->id !== $accountId) {
                continue;
            }

            if ($record->salt !== $expectedSalt || $record->verifier !== $expectedVerifier) {
                return false;
            }

            $this->saveVerifier($accountId, $salt, $verifier);

            return true;
        }

        return false;
    }

    /**
     * @return list<GameAccountRecord>
     */
    public function searchByUsername(string $partial, int $limit = 20): array
    {
        return [];
    }

    public function saveVerifier(int $accountId, string $salt, string $verifier): void
    {
        foreach ($this->byId as $id => $record) {
            if ($id === $accountId) {
                $updated = new GameAccountRecord($record->id, $record->username, $salt, $verifier);
                $this->byId[$id] = $updated;
                $this->byUsername[Srp6Verifier::asciiUpperOnlyLatin($record->username)] = $updated;
            }
        }
    }

    public function saveEmail(int $accountId, string $email): void
    {
        $this->emailsById[$accountId] = $email;
    }

    public function addAccount(int $id, string $displayUsername, string $password): GameAccountRecord
    {
        $canonicalUsername = Srp6Verifier::asciiUpperOnlyLatin($displayUsername);
        $registration = Srp6Verifier::makeRegistrationData($canonicalUsername, $password);
        $record = new GameAccountRecord($id, $displayUsername, $registration->salt, $registration->verifier);
        $this->byUsername[$canonicalUsername] = $record;
        $this->byId[$id] = $record;

        return $record;
    }
}
