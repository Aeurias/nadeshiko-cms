<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\App\Http\Support\FormValues;
use App\Auth\CmsAccountRepositoryInterface;
use App\Auth\CmsAccountSource;
use App\Auth\OAuth\OAuthExchangeException;
use App\Auth\OAuth\OAuthIdentityRepositoryInterface;
use App\Auth\OAuth\OAuthUserProfile;
use App\Auth\OAuth\OAuthStateService;
use App\Auth\OAuth\SteamOpenIdParameters;
use App\Auth\OAuth\SteamOpenIdProvider;
use App\Auth\SecurityEventRepositoryInterface;
use App\Auth\SecurityEventType;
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
 * Steam OpenID start/callback. Mint signed state, bind it to the
 * browser cookie, redirect to Steam. On return, state must match
 * and Steam must confirm the assertion server-to-server. Until
 * then the query string proves fuck all. Failures all look the
 * same. Signed-in links only. Signed-out needs an existing
 * identity row. Ban check before minting, never on linking.
 */
final class SteamAuthHandler
{
    public const string STATE_COOKIE_NAME = '__Host-wow-oauth-state';

    private readonly SteamSignIn $signIn;

    private readonly SteamCallbackGuard $guard;

    public function __construct(
        private readonly SteamOpenIdProvider $steam,
        private readonly OAuthStateService $states,
        private readonly OAuthIdentityRepositoryInterface $identities,
        private readonly SessionService $sessions,
        private readonly AuthPageRenderer $pages,
        private readonly ?SecurityEventRepositoryInterface $securityEvents = null,
        private readonly ?CmsAccountRepositoryInterface $cmsAccounts = null,
        private readonly ?HttpSupport $http = null,
        /** @var null|Closure(): DateTimeImmutable */
        private readonly ?Closure $clock = null,
        private readonly ?WebsiteBanRepositoryInterface $websiteBans = null,
    ) {
        $this->signIn = new SteamSignIn(
            $identities,
            $sessions,
            $pages,
            self::STATE_COOKIE_NAME,
            $this->now(...),
            $cmsAccounts,
            $websiteBans,
            $securityEvents,
        );
        $this->guard = new SteamCallbackGuard($states, $http);
    }

    public function start(
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): ResponseInterface {
        $limited = $this->guard->rateLimited($request, $response);
        if ($limited !== null) {
            return $limited;
        }

        $state = $this->states->issue();

        return $response
            ->withHeader('Location', $this->steam->authorizationUrl($state))
            ->withStatus(303)
            ->withAddedHeader(
                'Set-Cookie',
                self::STATE_COOKIE_NAME . '=' . $state
                . '; Path=/; Secure; HttpOnly; SameSite=Lax; Max-Age=' . OAuthStateService::TTL_SECONDS,
            );
    }

    public function callback(
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): ResponseInterface {
        $query = $request->getQueryParams();
        $queryState = $query['state'] ?? null;
        $queryState = is_string($queryState) ? $queryState : '';

        $cookieState = $this->cookieValueFromRequest($request, self::STATE_COOKIE_NAME) ?? '';
        if (!$this->guard->callbackStateIsValid($query, $queryState, $cookieState)) {
            return $this->recorded($request, $this->genericFailure($request, $response));
        }

        $limited = $this->guard->rateLimited($request, $response);
        if ($limited !== null) {
            return $limited;
        }

        try {
            $profile = $this->steam->verifyAssertion(SteamOpenIdRequest::params($request));
        } catch (OAuthExchangeException) {
            return $this->recorded($request, $this->genericFailure($request, $response));
        }

        $provider = $this->steam->name();

        $existingSession = $this->sessions->find(
            $this->cookieValueFromRequest($request, SessionService::COOKIE_NAME) ?? '',
        );
        if ($existingSession !== null) {
            return $this->recorded(
                $request,
                $this->linkToExistingSession($request, $response, $provider, $profile, $existingSession),
            );
        }

        return $this->recorded(
            $request,
            $this->signIn->signIn(
                $request,
                $response,
                $provider,
                $profile,
                $this->clientIp($request),
            ),
        );
    }

    private function recorded(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        if ($response->getStatusCode() === 303) {
            $this->guard->recordSuccess($request);
        } else {
            $this->guard->recordFailure($request);
        }

        return $response;
    }

    private function linkToExistingSession(
        ServerRequestInterface $request,
        ResponseInterface $response,
        string $provider,
        OAuthUserProfile $profile,
        SessionRecord $existingSession,
    ): ResponseInterface {
        $existingIdentity = $this->identities->findByProvider($provider, $profile->providerUserId);
        if (!$this->stepUpFresh($existingSession->stepUpAt)
            || ($existingIdentity !== null && $existingIdentity->accountId !== $existingSession->accountId)) {
            return $this->genericFailure($request, $response);
        }

        $linked = $this->identities->linkAccount(
            $provider,
            $profile->providerUserId,
            $existingSession->accountId,
            $profile->email,
        );
        if ($linked->accountId !== $existingSession->accountId) {
            return $this->genericFailure($request, $response);
        }
        if ($this->securityEvents !== null) {
            try {
                $this->securityEvents->record(
                    $existingSession->accountId,
                    null,
                    SecurityEventType::OauthLinked,
                    'oauth:' . $provider,
                    $this->clientIp($request),
                    HttpSupport::userAgent($request),
                );
            } catch (Throwable) {
            }
        }

        return $this->redirectToSecurityActivity($response);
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

    private function genericFailure(
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): ResponseInterface {
        if ($this->securityEvents !== null) {
            try {
                $this->securityEvents->record(
                    null,
                    '',
                    SecurityEventType::LoginFailure,
                    'steam',
                    $this->clientIp($request),
                    HttpSupport::userAgent($request),
                );
            } catch (Throwable) {
                // Best-effort: a failed audit write must not change the answer.
            }
        }

        $rendered = $this->pages->renderPublicPage($request, $response, 'auth/message.twig', [
            'heading' => 'Sign-in not completed',
            'message' => 'Sign-in was not completed. Please sign in with your password, or start again.',
        ]);

        return $rendered->withAddedHeader('Set-Cookie', self::expiredStateCookieHeader());
    }

    private function redirectToSecurityActivity(ResponseInterface $response): ResponseInterface
    {
        return $response
            ->withHeader('Location', '/profile/sign-in-methods')
            ->withStatus(303)
            ->withAddedHeader('Set-Cookie', self::expiredStateCookieHeader());
    }

    private static function expiredStateCookieHeader(): string
    {
        return self::STATE_COOKIE_NAME . '='
        . '; Expires=Thu, 01 Jan 1970 00:00:00 GMT'
        . '; Path=/; Secure; HttpOnly; SameSite=Lax; Max-Age=0';
    }

    private function clientIp(ServerRequestInterface $request): string
    {
        return $this->http !== null
            ? $this->http->clientIp($request)
            : FormValues::clientIp($request);
    }

    private function cookieValueFromRequest(ServerRequestInterface $request, string $name): ?string
    {
        $cookie = $request->getCookieParams()[$name] ?? null;
        if (is_string($cookie) && $cookie !== '') {
            return $cookie;
        }

        foreach (explode(';', $request->getHeaderLine('Cookie')) as $part) {
            $pair = explode('=', trim($part), 2);
            if (count($pair) === 2 && trim($pair[0]) === $name && trim($pair[1]) !== '') {
                return trim($pair[1]);
            }
        }

        return null;
    }
}
