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
use App\Auth\WebsiteBanRepositoryInterface;
use App\Session\CsrfService;
use App\Session\SessionService;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * Completes a verified passkey sign-in exactly like LoginHandler.
 *
 * A website ban is checked first and ends the account's sessions,
 * answering the same generic refusal as a failed ceremony. Any prior
 * session carried by the request is revoked next, so a planted or
 * pre-login token cannot survive sign-in. Claim
 * restriction is decided from the CMS verified-email state, and any
 * CMS lookup failure fails closed to restricted. The response sets
 * the session cookie, the expired pre-auth cookie, and the session
 * CSRF cookie carrying the raw token shown once.
 */
final class PasskeySignIn
{
    public function __construct(
        private readonly SessionService $sessions,
        private readonly HttpSupport $http,
        private readonly PasskeySecurityEvents $events,
        private readonly ?CmsAccountRepositoryInterface $cmsAccounts = null,
        private readonly ?WebsiteBanRepositoryInterface $websiteBans = null,
    ) {
    }

    public function complete(
        int $accountId,
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): ResponseInterface {
        // A website ban is enforced before a new session is minted, the
        // same rule as password login. The answer matches the handler's
        // refused sign-in so an anonymous caller learns nothing about
        // the ban.
        if ($this->websiteBans !== null
            && $this->websiteBans->isBanned($accountId, new DateTimeImmutable('now', new DateTimeZone('UTC')))) {
            $this->sessions->destroyAllForAccount($accountId);
            $this->events->recordLoginFailure(
                $this->http->clientIp($request),
                HttpSupport::userAgent($request),
            );

            return HttpSupport::jsonResponse($response, 400, ['error' => 'passkey_verification_failed']);
        }

        $priorSessionToken = $this->http->sessionTokenFromRequest($request);
        if ($priorSessionToken !== '' && $this->sessions->find($priorSessionToken) !== null) {
            $this->sessions->destroy($priorSessionToken);
        }

        $verified = true;
        if ($this->cmsAccounts !== null) {
            try {
                $record = $this->cmsAccounts->ensureForAccount($accountId, CmsAccountSource::Claim);
                $verified = $record->emailVerifiedAt !== null;
            } catch (Throwable) {
                $verified = false;
            }
        }

        $created = $this->sessions->create(
            $accountId,
            'passkey',
            false,
            $this->http->clientIp($request),
            HttpSupport::userAgent($request),
            claimRestricted: !$verified,
        );
        $this->events->recordLoginSuccess(
            $accountId,
            $this->http->clientIp($request),
            HttpSupport::userAgent($request),
        );

        $parameters = $this->sessions->cookieParametersFor($created->rawToken, $created->record);
        $successResponse = $response
            ->withHeader('Set-Cookie', HttpSupport::cookieHeader($parameters))
            ->withAddedHeader('Set-Cookie', HttpSupport::expiredPreAuthCookieHeader())
            ->withAddedHeader(
                'Set-Cookie',
                CsrfService::SESSION_CSRF_COOKIE_NAME . '=' . $created->rawCsrfToken
                    . '; Path=' . CsrfService::COOKIE_PATH . '; Secure; HttpOnly; SameSite=Lax',
            );

        return HttpSupport::jsonResponse($successResponse, 200, [
            'status' => 'ok',
            'csrf_token' => $created->rawCsrfToken,
            'redirect' => $created->record->claimRestricted ? '/auth/claim' : '/profile',
        ]);
    }
}
