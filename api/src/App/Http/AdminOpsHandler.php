<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Auth\AccountRepositoryInterface;
use App\Auth\AdminAccountRepositoryInterface;
use App\Auth\TokenRepositoryInterface;
use App\Auth\TokenService;
use App\Auth\WebsiteBanRepositoryInterface;
use App\Characters\CharacterRepositoryInterface;
use App\Mail\EmailTokenLinkFactory;
use App\Mail\MailerInterface;
use App\RateLimit\RateLimiterInterface;
use App\Session\SessionRepositoryInterface;
use App\Session\SessionService;
use App\Tool\CharacterDumpTool;
use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Admin-only operations: website bans, forced password resets,
 * session termination and character pdump transfers.
 *
 * Facade over the single-purpose collaborators beside it:
 * AdminOpsRequestGate, AdminOpsBanActions, AdminOpsPasswordReset,
 * AdminOpsSessionTermination and AdminOpsPdumpTransfer. Every
 * public signature here is unchanged, so callers and routes call
 * this class exactly as before.
 */
final class AdminOpsHandler
{
    private readonly AdminOpsRequestGate $gate;

    private readonly AccountRepositoryInterface $accounts;

    private readonly AdminOpsBanActions $banActions;

    private readonly AdminOpsPasswordReset $passwordReset;

    private readonly AdminOpsSessionTermination $sessionTermination;

    private readonly AdminOpsPdumpTransfer $pdumpTransfer;

    /**
     * @param null|Closure(string): ?string $storedEmailLookup
     */
    public function __construct(
        ProfileSessionResolver $resolver,
        AdminAccountRepositoryInterface $admins,
        WebsiteBanRepositoryInterface $bans,
        AccountRepositoryInterface $accounts,
        SessionService $sessions,
        SessionRepositoryInterface $sessionRepository,
        HttpSupport $http,
        TokenService $tokens,
        ?TokenRepositoryInterface $tokenRepository,
        MailerInterface $mailer,
        EmailTokenLinkFactory $emailLinks,
        ?RateLimiterInterface $rateLimiter = null,
        ?CharacterRepositoryInterface $characters = null,
        ?CharacterDumpTool $characterDump = null,
        ?Closure $storedEmailLookup = null,
    ) {
        $this->gate = new AdminOpsRequestGate($resolver, $admins, $http);
        $this->accounts = $accounts;
        $this->banActions = new AdminOpsBanActions($this->gate, $bans, $sessions, $tokens);
        $this->passwordReset = new AdminOpsPasswordReset(
            $this->gate,
            $accounts,
            $sessions,
            $tokens,
            $tokenRepository,
            $mailer,
            $emailLinks,
            $storedEmailLookup,
        );
        $this->sessionTermination = new AdminOpsSessionTermination(
            $this->gate,
            $sessionRepository,
            $rateLimiter,
            $accounts,
        );
        $this->pdumpTransfer = new AdminOpsPdumpTransfer($this->gate, $characters, $characterDump);
    }

    public function ban(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->banActions->ban($request, $response);
    }

    public function unban(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->banActions->unban($request, $response);
    }

    public function searchPlayers(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $gate = $this->gate->gate($request, $response);
        if ($gate instanceof ResponseInterface) {
            return $gate;
        }

        $query = trim(HttpSupport::stringValue($gate['values'], 'q'));
        if (mb_strlen($query, 'UTF-8') < 2) {
            return HttpSupport::jsonResponse($response, 400, ['error' => 'invalid_search']);
        }

        $players = [];
        foreach ($this->accounts->searchByUsername($query, 20) as $account) {
            $players[] = ['account_id' => $account->id, 'username' => $account->username];
        }

        return HttpSupport::jsonResponse($response, 200, ['players' => $players]);
    }

    public function forcePasswordReset(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->passwordReset->forcePasswordReset($request, $response);
    }

    public function terminateSessions(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->sessionTermination->terminateSessions($request, $response);
    }

    public function pdumpTransfer(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->pdumpTransfer->transfer($request, $response);
    }
}
