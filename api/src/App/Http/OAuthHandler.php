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
use App\Auth\OAuth\OAuthIdentityRepositoryInterface;
use App\Auth\OAuth\OAuthProviderInterface;
use App\Auth\OAuth\OAuthStateService;
use App\Auth\SecurityEventRepositoryInterface;
use App\Auth\WebsiteBanRepositoryInterface;
use App\RateLimit\RateLimiterInterface;
use App\Session\CsrfService;
use App\Session\SessionService;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * OAuth start, callback and unlink entry points.
 *
 * start() mints a signed state value, binds it to this browser in
 * the __Host- state cookie, and redirects to the provider. callback()
 * delegates to OAuthCallbackFlow, which verifies the state cookie,
 * signature and expiry before exchanging the code and then links or
 * signs in. unlink() removes one provider identity from the
 * signed-in account after the claim, CSRF and step-up gates.
 *
 * The CSRF collaborator is injected for a follow-up and is stored
 * but not read yet.
 */
final class OAuthHandler
{
    public const string STATE_COOKIE_NAME = '__Host-wow-oauth-state';

    private readonly OAuthResponses $responses;

    private readonly OAuthSecurityEvents $events;

    private readonly ClientIpResolver $clientIps;

    private readonly OAuthRateLimitGate $rateLimit;

    private readonly OAuthCallbackFlow $callbackFlow;

    /**
     * @param array<string, OAuthProviderInterface> $providers map key is the stored provider name
     */
    public function __construct(
        private readonly array $providers,
        private readonly OAuthStateService $states,
        private readonly OAuthIdentityRepositoryInterface $identities,
        private readonly AccountRepositoryInterface $accounts,
        private readonly SessionService $sessions,
        // @phpstan-ignore property.onlyWritten
        private readonly CsrfService $csrf,
        private readonly AuthPageRenderer $pages,
        private readonly ?SecurityEventRepositoryInterface $securityEvents = null,
        private readonly ?CmsAccountRepositoryInterface $cmsAccounts = null,
        private readonly ?HttpSupport $http = null,
        /** @var null|Closure(): DateTimeImmutable */
        private readonly ?Closure $clock = null,
        private readonly ?RateLimiterInterface $rateLimiter = null,
        private readonly ?WebsiteBanRepositoryInterface $websiteBans = null,
    ) {
        $this->responses = new OAuthResponses($this->pages, self::STATE_COOKIE_NAME);
        $this->events = new OAuthSecurityEvents($this->securityEvents);
        $this->clientIps = new ClientIpResolver($this->http);
        $this->rateLimit = new OAuthRateLimitGate($this->rateLimiter);
        $this->callbackFlow = new OAuthCallbackFlow(
            $this->states,
            $this->identities,
            $this->accounts,
            $this->sessions,
            $this->responses,
            $this->events,
            $this->clientIps,
            self::STATE_COOKIE_NAME,
            $this->cmsAccounts,
            $this->clock,
            $this->websiteBans,
        );
    }

    public function start(
        string $provider,
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): ResponseInterface {
        $blocked = $this->rateLimit->blocked($this->clientIps->resolve($request), $response);
        if ($blocked !== null) {
            return $blocked;
        }

        $providerImplementation = $this->providers[$provider] ?? null;
        if ($providerImplementation === null) {
            return HttpSupport::jsonResponse($response, 404, ['error' => 'oauth_provider_unavailable']);
        }

        $pair = $this->states->issuePair();
        $state = $pair['state'];

        try {
            $location = $providerImplementation->authorizationUrl($state, $pair['codeVerifier']);
        } catch (Throwable) {
            return $this->responses->genericFailure($request, $response);
        }

        return $response
            ->withHeader('Location', $location)
            ->withStatus(303)
            ->withAddedHeader('Set-Cookie', $this->responses->stateCookie($state));
    }

    /**
     * Unlink one provider identity from the signed-in account.
     *
     * There is deliberately no last-identity guard: the password
     * remains the root credential and recovery path, so removing
     * the last OAuth identity can never lock the account out.
     */
    public function unlink(
        string $provider,
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): ResponseInterface {
        $session = $this->sessions->find(
            RequestCookies::value($request, SessionService::COOKIE_NAME) ?? '',
        );
        if ($session === null) {
            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        if ($this->websiteBans !== null
            && $this->websiteBans->isBanned($session->accountId, $this->now())) {
            $this->sessions->destroyAllForAccount($session->accountId);

            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        $claimFailure = HttpSupport::requireVerifiedClaim($session);
        if ($claimFailure !== null) {
            return $claimFailure;
        }

        if ($this->http === null) {
            return HttpSupport::jsonResponse($response, 503, ['error' => 'oauth_unavailable']);
        }

        $values = $this->http->formValues($request);
        $failure = $this->http->requireCsrf($request, $response, $values);
        if ($failure !== null) {
            return $this->wantsHtml($request)
                ? $this->unlinkRedirect($response, 'csrf_failed')
                : $failure;
        }

        if (!$this->stepUpFresh($session->stepUpAt)) {
            return $this->unlinkAnswer($request, $response, 403, 'step_up_required');
        }

        if ($this->identities->findForAccount($provider, $session->accountId) === null) {
            return $this->unlinkAnswer($request, $response, 404, 'oauth_not_linked');
        }

        $this->identities->deleteForAccount($provider, $session->accountId);

        $this->events->recordUnlinked(
            $session->accountId,
            $provider,
            $this->clientIps->resolve($request),
            HttpSupport::userAgent($request),
        );

        if ($this->wantsHtml($request)) {
            return $this->unlinkRedirect($response);
        }

        return HttpSupport::jsonResponse($response, 200, ['status' => 'ok']);
    }

    /**
     * A browser form post cannot read a JSON answer, so HTML
     * requests go back to the sign-in methods page, with an error
     * code when the action was refused.
     */
    private function unlinkAnswer(
        ServerRequestInterface $request,
        ResponseInterface $response,
        int $status,
        string $error,
    ): ResponseInterface {
        if ($this->wantsHtml($request)) {
            return $this->unlinkRedirect($response, $error);
        }

        return HttpSupport::jsonResponse($response, $status, ['error' => $error]);
    }

    private function unlinkRedirect(ResponseInterface $response, ?string $error = null): ResponseInterface
    {
        $location = '/profile/sign-in-methods';
        if ($error !== null) {
            $location .= '?error=' . rawurlencode($error);
        }

        return $response->withStatus(303)->withHeader('Location', $location);
    }

    private function wantsHtml(ServerRequestInterface $request): bool
    {
        return str_contains($request->getHeaderLine('Accept'), 'text/html');
    }

    public function callback(
        string $provider,
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): ResponseInterface {
        $clientIp = $this->clientIps->resolve($request);
        $blocked = $this->rateLimit->blocked($clientIp, $response);
        if ($blocked !== null) {
            return $blocked;
        }

        $result = $this->callbackFlow->handle(
            $provider,
            $this->providers[$provider] ?? null,
            $request,
            $response,
        );

        if ($result->getStatusCode() === 303) {
            $this->rateLimit->recordSuccess($clientIp);
        } else {
            $this->rateLimit->recordFailure($clientIp);
        }

        return $result;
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
