<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Auth\CmsAccountRepositoryInterface;
use App\Auth\CmsAccountSource;
use App\Auth\OAuth\OAuthIdentityRepositoryInterface;
use App\Auth\OAuth\OAuthUserProfile;
use App\Auth\SecurityEventRepositoryInterface;
use App\Auth\SecurityEventType;
use App\Auth\WebsiteBanRepositoryInterface;
use App\Session\CsrfService;
use App\Session\SessionService;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * The new-session half of a Steam callback: identity lookup, the website
 * ban gate, claim restriction, session minting and login cookies. Linking
 * to an already signed-in session stays in SteamAuthHandler because it
 * creates no session.
 */
final class SteamSignIn
{
    /**
     * @param Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private readonly OAuthIdentityRepositoryInterface $identities,
        private readonly SessionService $sessions,
        private readonly AuthPageRenderer $pages,
        private readonly string $stateCookieName,
        private readonly Closure $clock,
        private readonly ?CmsAccountRepositoryInterface $cmsAccounts = null,
        private readonly ?WebsiteBanRepositoryInterface $websiteBans = null,
        private readonly ?SecurityEventRepositoryInterface $securityEvents = null,
    ) {
    }

    public function signIn(
        ServerRequestInterface $request,
        ResponseInterface $response,
        string $provider,
        OAuthUserProfile $profile,
        string $clientIp,
    ): ResponseInterface {
        $identity = $this->identities->findByProvider($provider, $profile->providerUserId);
        if ($identity === null) {
            return $this->genericFailure($request, $response);
        }

        // A website ban is enforced before a new session is minted, the
        // same rule as password login. It is deliberately not checked on
        // the linking path: that callback reuses the caller's existing
        // session and creates no new one.
        if ($this->websiteBans !== null
            && $this->websiteBans->isBanned($identity->accountId, ($this->clock)())) {
            $this->sessions->destroyAllForAccount($identity->accountId);
            $this->recordEvent($identity->accountId, $provider, $request, $clientIp, SecurityEventType::LoginFailure);

            return $this->genericFailure($request, $response);
        }

        $created = $this->sessions->create(
            $identity->accountId,
            'oauth:' . $provider,
            false,
            $clientIp,
            HttpSupport::userAgent($request),
            claimRestricted: $this->claimRestrictedFor($identity->accountId),
        );
        $this->identities->touchLogin(
            $provider,
            $profile->providerUserId,
            new DateTimeImmutable('now', new DateTimeZone('UTC')),
        );
        $this->recordEvent($identity->accountId, $provider, $request, $clientIp, SecurityEventType::LoginSuccess);

        $parameters = $this->sessions->cookieParametersFor($created->rawToken, $created->record);
        $destination = $created->record->claimRestricted ? '/auth/claim' : '/profile';

        return $response
            ->withHeader('Location', $destination)
            ->withStatus(303)
            ->withAddedHeader('Set-Cookie', $this->expiredStateCookieHeader())
            ->withAddedHeader('Set-Cookie', HttpSupport::cookieHeader($parameters))
            ->withAddedHeader(
                'Set-Cookie',
                CsrfService::SESSION_CSRF_COOKIE_NAME . '=' . $created->rawCsrfToken
                . '; Path=' . CsrfService::COOKIE_PATH . '; Secure; HttpOnly; SameSite=Lax',
            );
    }

    private function claimRestrictedFor(int $accountId): bool
    {
        if ($this->cmsAccounts === null) {
            return false;
        }

        try {
            $cmsAccount = $this->cmsAccounts->ensureForAccount($accountId, CmsAccountSource::Claim);

            return $cmsAccount->emailVerifiedAt === null;
        } catch (Throwable) {
            return true;
        }
    }

    private function recordEvent(
        int $accountId,
        string $provider,
        ServerRequestInterface $request,
        string $clientIp,
        SecurityEventType $type,
    ): void {
        if ($this->securityEvents === null) {
            return;
        }

        try {
            $this->securityEvents->record(
                $accountId,
                null,
                $type,
                'oauth:' . $provider,
                $clientIp,
                HttpSupport::userAgent($request),
            );
        } catch (Throwable) {
        }
    }

    private function genericFailure(
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): ResponseInterface {
        $rendered = $this->pages->renderPublicPage($request, $response, 'auth/message.twig', [
            'heading' => 'Sign-in not completed',
            'message' => 'Sign-in was not completed. Please sign in with your password, or start again.',
        ]);

        return $rendered->withAddedHeader('Set-Cookie', $this->expiredStateCookieHeader());
    }

    private function expiredStateCookieHeader(): string
    {
        return $this->stateCookieName . '='
        . '; Expires=Thu, 01 Jan 1970 00:00:00 GMT'
        . '; Path=/; Secure; HttpOnly; SameSite=Lax; Max-Age=0';
    }
}
