<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Auth\AccountRepositoryInterface;
use App\Auth\CmsAccountRepositoryInterface;
use App\Auth\CmsAccountSource;
use App\Auth\OAuth\OAuthExchangeException;
use App\Auth\OAuth\OAuthIdentityRepositoryInterface;
use App\Auth\OAuth\OAuthProviderInterface;
use App\Auth\OAuth\OAuthStateService;
use App\Auth\OAuth\OAuthUserProfile;
use App\Auth\WebsiteBanRepositoryInterface;
use App\Session\CsrfService;
use App\Session\SessionRecord;
use App\Session\SessionService;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * OAuth callback. State must verify before any code exchange.
 * Every failure gets the same generic page. Do not leak which
 * check failed. Signed-in means link only, mint nothing.
 * Signed-out means sign in only if an identity row exists.
 * No auto-create. No linking by email. Ban check on sign-in
 * only, before minting. claimRestricted fails closed on error.
 */
final class OAuthCallbackFlow
{
    public function __construct(
        private readonly OAuthStateService $states,
        private readonly OAuthIdentityRepositoryInterface $identities,
        private readonly AccountRepositoryInterface $accounts,
        private readonly SessionService $sessions,
        private readonly OAuthResponses $responses,
        private readonly OAuthSecurityEvents $events,
        private readonly ClientIpResolver $clientIps,
        private readonly string $stateCookieName,
        private readonly ?CmsAccountRepositoryInterface $cmsAccounts = null,
        private readonly ?Closure $clock = null,
        private readonly ?WebsiteBanRepositoryInterface $websiteBans = null,
    ) {
    }

    public function handle(
        string $provider,
        ?OAuthProviderInterface $providerImplementation,
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): ResponseInterface {
        if ($providerImplementation === null) {
            return $this->callbackFailure($provider, $request, $response);
        }

        $verified = $this->verifiedRequestValues($request);
        if ($verified === null) {
            return $this->callbackFailure($provider, $request, $response);
        }

        try {
            $profile = $providerImplementation->exchangeCode($verified['code'], $verified['codeVerifier']);
        } catch (OAuthExchangeException) {
            return $this->callbackFailure($provider, $request, $response);
        }

        $existingSession = $this->sessions->find(
            RequestCookies::value($request, SessionService::COOKIE_NAME) ?? '',
        );
        if ($existingSession !== null) {
            return $this->linkToSession($provider, $profile, $existingSession, $request, $response);
        }

        return $this->signIn($provider, $profile, $request, $response);
    }

    /**
     * The state cookie must equal the returned state, and the state
     * signature and expiry must verify, before any exchange.
     *
     * @return null|array{code: string, codeVerifier: string}
     */
    private function verifiedRequestValues(ServerRequestInterface $request): ?array
    {
        $query = $request->getQueryParams();
        $queryState = $query['state'] ?? null;
        $queryState = is_string($queryState) ? $queryState : '';
        $code = $query['code'] ?? null;
        $code = is_string($code) ? $code : '';

        $cookieState = RequestCookies::value($request, $this->stateCookieName) ?? '';
        if ($queryState === '' || $code === '' || $cookieState === ''
            || !hash_equals($cookieState, $queryState)
            || !$this->states->verify($queryState)) {
            return null;
        }

        $codeVerifier = $this->states->verifyAndExtractVerifier($queryState);
        if ($codeVerifier === null) {
            return null;
        }

        return ['code' => $code, 'codeVerifier' => $codeVerifier];
    }

    private function linkToSession(
        string $provider,
        OAuthUserProfile $profile,
        SessionRecord $existingSession,
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): ResponseInterface {
        $existingIdentity = $this->identities->findByProvider($provider, $profile->providerUserId);
        if (!$this->stepUpFresh($existingSession->stepUpAt)
            || ($existingIdentity !== null && $existingIdentity->accountId !== $existingSession->accountId)) {
            // A refused link while signed in is not a sign-in attempt:
            // the generic answer is the whole audit signal here, so no
            // LoginFailure event is recorded and none is mislabelled.
            return $this->responses->genericFailure($request, $response);
        }

        $linked = $this->identities->linkAccount(
            $provider,
            $profile->providerUserId,
            $existingSession->accountId,
            $profile->email,
        );
        if ($linked->accountId !== $existingSession->accountId) {
            return $this->responses->genericFailure($request, $response);
        }

        $this->events->recordLinked(
            $existingSession->accountId,
            $provider,
            $this->clientIps->resolve($request),
            HttpSupport::userAgent($request),
        );

        return $this->responses->redirectTo($response, '/profile/sign-in-methods');
    }

    private function signIn(
        string $provider,
        OAuthUserProfile $profile,
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): ResponseInterface {
        $identity = $this->identities->findByProvider($provider, $profile->providerUserId);
        if ($identity === null) {
            return $this->callbackFailure($provider, $request, $response);
        }

        if ($this->accounts->findById($identity->accountId) === null) {
            return $this->callbackFailure($provider, $request, $response, $identity->accountId);
        }

        // Ban check here only, same as password login. Not on the
        // linking path above: no new session is minted there.
        if ($this->websiteBans !== null
            && $this->websiteBans->isBanned($identity->accountId, $this->now())) {
            $this->sessions->destroyAllForAccount($identity->accountId);

            return $this->callbackFailure($provider, $request, $response, $identity->accountId);
        }

        $claimRestricted = false;
        if ($this->cmsAccounts !== null) {
            try {
                $cmsAccount = $this->cmsAccounts->ensureForAccount(
                    $identity->accountId,
                    CmsAccountSource::Claim,
                );
                $claimRestricted = $cmsAccount->emailVerifiedAt === null;
            } catch (Throwable) {
                $claimRestricted = true;
            }
        }

        $created = $this->sessions->create(
            $identity->accountId,
            'oauth:' . $provider,
            false,
            $this->clientIps->resolve($request),
            HttpSupport::userAgent($request),
            claimRestricted: $claimRestricted,
        );
        $this->identities->touchLogin(
            $provider,
            $profile->providerUserId,
            new DateTimeImmutable('now', new DateTimeZone('UTC')),
        );
        $this->events->recordLoginSuccess(
            $identity->accountId,
            $provider,
            $this->clientIps->resolve($request),
            HttpSupport::userAgent($request),
        );

        $parameters = $this->sessions->cookieParametersFor($created->rawToken, $created->record);

        $destination = $claimRestricted ? '/auth/claim' : '/profile';

        return $this->responses->redirectTo($response, $destination)
            ->withAddedHeader('Set-Cookie', HttpSupport::cookieHeader($parameters))
            ->withAddedHeader('Set-Cookie', LoginSessionCookies::sessionCsrfCookieHeader(
                $created->rawCsrfToken,
                $created->record->absoluteExpiresAt->getTimestamp(),
            ));
    }

    private function callbackFailure(
        string $provider,
        ServerRequestInterface $request,
        ResponseInterface $response,
        ?int $accountId = null,
    ): ResponseInterface {
        $this->events->recordLoginFailure(
            $accountId,
            $provider,
            $this->clientIps->resolve($request),
            HttpSupport::userAgent($request),
        );

        return $this->responses->genericFailure($request, $response);
    }

    private function stepUpFresh(?DateTimeImmutable $stepUpAt): bool
    {
        if ($stepUpAt === null) {
            return false;
        }

        $age = $this->now()->getTimestamp() - $stepUpAt->getTimestamp();

        return $age >= 0 && $age <= 300;
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
