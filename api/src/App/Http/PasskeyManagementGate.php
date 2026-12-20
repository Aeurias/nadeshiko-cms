<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Auth\WebsiteBanRepositoryInterface;
use App\Session\SessionRecord;
use App\Session\SessionService;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Gate order for the passkey management actions: session, then
 * step-up, then CSRF.
 *
 * An unauthenticated or stale caller gets the same answer whatever
 * form body was sent. The CSRF gate runs only after the session
 * resolves and the step-up proof is fresh, exactly like ClaimHandler.
 */
final class PasskeyManagementGate
{
    /**
     * @param Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private readonly SessionService $sessions,
        private readonly HttpSupport $http,
        private readonly Closure $clock,
        private readonly int $stepUpMaxAgeSeconds,
        private readonly ?WebsiteBanRepositoryInterface $bans = null,
    ) {
    }

    public function requireSession(
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): SessionRecord|ResponseInterface {
        $session = $this->sessionFromRequest($request);
        if ($session === null) {
            return $this->authenticationRequired($response);
        }

        if ($this->bans !== null
            && $this->bans->isBanned($session->accountId, new DateTimeImmutable('now', new DateTimeZone('UTC')))) {
            $this->sessions->destroyAllForAccount($session->accountId);

            return $this->authenticationRequired($response);
        }

        $claimFailure = HttpSupport::requireVerifiedClaim($session);
        if ($claimFailure !== null) {
            return $claimFailure;
        }

        if (!$this->isStepUpFresh($session)) {
            // A browser page redirects to the step-up form; an API
            // caller keeps the JSON answer.
            if (str_contains($request->getHeaderLine('Accept'), 'text/html')) {
                $return = rawurlencode($request->getUri()->getPath());

                return $response->withStatus(303)
                    ->withHeader('Location', '/profile/step-up?return=' . $return);
            }

            return $this->stepUpRequired($response);
        }

        return $session;
    }

    /**
     * @return array{session: SessionRecord, values: array<string, mixed>}|ResponseInterface
     */
    public function requireSessionAndCsrf(
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): array|ResponseInterface {
        $session = $this->requireSession($request, $response);
        if ($session instanceof ResponseInterface) {
            return $session;
        }

        $values = $this->http->formValues($request);
        $failure = $this->http->requireCsrf($request, $response, $values);
        if ($failure !== null) {
            return $failure;
        }

        return ['session' => $session, 'values' => $values];
    }

    public function authenticationRequired(ResponseInterface $response): ResponseInterface
    {
        return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
    }

    private function stepUpRequired(ResponseInterface $response): ResponseInterface
    {
        return HttpSupport::jsonResponse($response, 403, ['error' => 'step_up_required']);
    }

    private function sessionFromRequest(ServerRequestInterface $request): ?SessionRecord
    {
        $token = $this->http->sessionTokenFromRequest($request);
        if ($token === '') {
            return null;
        }

        return $this->sessions->find($token);
    }

    private function isStepUpFresh(SessionRecord $session): bool
    {
        if ($session->stepUpAt === null) {
            return false;
        }

        $ageSeconds = ($this->clock)()->getTimestamp() - $session->stepUpAt->getTimestamp();

        return $ageSeconds >= 0 && $ageSeconds <= $this->stepUpMaxAgeSeconds;
    }
}
