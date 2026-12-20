<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Auth\AccountRepositoryInterface;
use App\Auth\SecurityEventRepositoryInterface;
use App\Auth\SecurityEventType;
use App\Auth\Srp6Verifier;
use App\RateLimit\RateLimitScope;
use App\Session\SessionService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * The password step-up page for sensitive profile actions.
 *
 * Some pages (data export, passkey management) require a fresh
 * proof that the visitor knows the account password. Instead of a
 * raw 403 JSON body, a browser is sent here, enters the password
 * once, and returns to the page it asked for.
 *
 * The password is verified against the game account exactly like
 * the password change page, sharing its rate-limit bucket: both
 * verify the same secret, so one shared delay ladder is correct.
 * A correct password marks the session's step-up time.
 */
final class ProfileStepUpHandler
{
    public function __construct(
        private readonly ProfileSessionResolver $resolver,
        private readonly SessionService $sessions,
        private readonly HttpSupport $http,
        private readonly AuthPageRenderer $pages,
        private readonly ?AccountRepositoryInterface $accounts = null,
        private readonly ?SecurityEventRepositoryInterface $securityEvents = null,
    ) {
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        if ($this->resolver->resolve($request) === null) {
            return $this->signInRequired($response);
        }

        return $this->render($request, $response, '', $this->returnPath($request));
    }

    public function submit(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $current = $this->resolver->resolve($request);
        if ($current === null) {
            return $this->signInRequired($response);
        }

        $values = $this->http->formValues($request);
        $failure = $this->http->requireCsrf($request, $response, $values);
        if ($failure !== null) {
            return $failure;
        }

        $returnPath = HttpSupport::safeReturnPath(HttpSupport::stringValue($values, 'return'));
        $limiterIdentifier = (string) $current->accountId;
        $decision = $this->http->checkRateLimit(RateLimitScope::PasswordChange->value, $limiterIdentifier);
        if (!$decision->allowed) {
            return HttpSupport::rateLimitedResponse($response, $decision->retryAfterSeconds);
        }

        $account = $this->accounts?->findById($current->accountId);
        if ($account === null) {
            return $this->render($request, $response, 'Sign in again to continue.', $returnPath, 401);
        }

        $canonicalUsername = Srp6Verifier::asciiUpperOnlyLatin($account->username);
        $passwordOk = Srp6Verifier::verify(
            $canonicalUsername,
            HttpSupport::stringValue($values, 'current_password'),
            $account->salt,
            $account->verifier,
        );
        if (!$passwordOk) {
            $this->http->recordRateLimitFailure(RateLimitScope::PasswordChange->value, $limiterIdentifier);
            $this->recordFailure($account->id, $canonicalUsername, $request);

            return $this->render($request, $response, 'That password was not accepted.', $returnPath, 400);
        }

        $rawSessionToken = $this->http->sessionTokenFromRequest($request);
        if ($rawSessionToken === '' || $this->sessions->markStepUp($rawSessionToken) === null) {
            return $this->signInRequired($response);
        }

        return $response->withStatus(303)->withHeader('Location', $returnPath);
    }

    private function render(
        ServerRequestInterface $request,
        ResponseInterface $response,
        string $error,
        string $returnPath,
        int $status = 200,
    ): ResponseInterface {
        $rendered = $this->pages->renderPublicPage($request, $response, 'profile/step-up.twig', [
            'csrf_token' => ProfileSessionSupport::csrfTokenFromRequest($request),
            'return_path' => $returnPath,
            'error' => $error,
        ]);

        return $status === 200 ? $rendered : $rendered->withStatus($status);
    }

    private function returnPath(ServerRequestInterface $request): string
    {
        $candidate = $request->getQueryParams()['return'] ?? null;
        $path = HttpSupport::safeReturnPath(is_string($candidate) ? $candidate : null);

        // This page only serves profile actions, so the generic
        // default ('/') lands the visitor on their profile instead.
        return $path === '/' ? '/profile' : $path;
    }

    private function signInRequired(ResponseInterface $response): ResponseInterface
    {
        return $response->withStatus(303)->withHeader('Location', '/auth/login');
    }

    private function recordFailure(int $accountId, string $canonicalUsername, ServerRequestInterface $request): void
    {
        if ($this->securityEvents === null) {
            return;
        }

        try {
            $this->securityEvents->record(
                $accountId,
                $canonicalUsername,
                SecurityEventType::LoginFailure,
                'step-up',
                $this->http->clientIp($request),
                HttpSupport::userAgent($request),
            );
        } catch (Throwable) {
            // Best-effort: storage must never change the answer.
        }
    }
}
