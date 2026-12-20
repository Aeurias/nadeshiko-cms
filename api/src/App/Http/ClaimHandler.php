<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Auth\AccountRepositoryInterface;
use App\Auth\CmsAccountRecord;
use App\Auth\CmsAccountRepositoryInterface;
use App\Auth\CmsAccountSource;
use App\Auth\TokenPurpose;
use App\Auth\TokenRepositoryInterface;
use App\Auth\TokenService;
use App\Auth\Srp6Verifier;
use App\Mail\AuthMailComposer;
use App\Mail\EmailTokenLinkFactory;
use App\Mail\MailDeliveryException;
use App\Mail\MailerInterface;
use App\Mail\OutgoingEmail;
use App\RateLimit\RateLimitScope;
use App\Session\SessionRecord;
use App\Session\SessionService;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Pre-CMS account claim page for restricted sessions.
 *
 * A sign-in without a verified CMS email lands here until the
 * address is verified. Submitting an address saves it as pending,
 * issues one verification token and mails the link only to that
 * pending address. The token is keyed by the canonical game
 * username when an account repository is injected (resolved by
 * session account id), so claim tokens can never collide with a
 * registrable numeric username; without one it falls back to the
 * decimal account id for legacy wiring.
 */
final class ClaimHandler
{
    public function __construct(
        private readonly SessionService $sessions,
        private readonly HttpSupport $http,
        private readonly AuthPageRenderer $pages,
        private readonly CmsAccountRepositoryInterface $cmsAccounts,
        private readonly TokenService $tokens,
        private readonly ?TokenRepositoryInterface $tokenRepository,
        private readonly MailerInterface $mailer,
        private readonly EmailTokenLinkFactory $emailLinks,
        private readonly ?AccountRepositoryInterface $accounts = null,
        private readonly ?AuthMailComposer $authMail = null,
    ) {
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        // find() without touch(): the claim page is where restricted
        // sessions land, and viewing it must not slide idle expiry
        // the way profile pages do.
        $session = $this->sessionFromRequest($request);
        if ($session === null) {
            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        $record = $this->cmsAccounts->findByAccountId($session->accountId);
        if ($this->isVerified($record)) {
            return $this->pages->renderPublicPage($request, $response, 'auth/message.twig', [
                'heading' => 'Email verified',
                'message' => 'Your email address has already been verified. You can sign in normally.',
            ]);
        }

        return $this->pages->renderAuthPage($request, $response, 'auth/claim.twig', [
            'email' => $record === null ? '' : ($record->pendingEmail ?? ''),
            'csrf_token' => $this->http->sessionCsrfTokenFromRequest($request),
        ]);
    }

    public function submit(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $values = $this->http->formValues($request);
        $failure = $this->http->requireCsrf($request, $response, $values);
        if ($failure !== null) {
            return $failure;
        }

        $session = $this->sessionFromRequest($request);
        if ($session === null) {
            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        // Claiming exists to establish the first verified address. A
        // verified account changes its address through the password
        // step-up flow, never here, so the show() gate applies to
        // submit() too.
        if ($this->isVerified($this->cmsAccounts->findByAccountId($session->accountId))) {
            return HttpSupport::jsonResponse($response, 409, ['error' => 'already_verified']);
        }

        $ipIdentifier = HttpSupport::rateLimitIpIdentifier($this->http->clientIp($request));
        $decision = $this->http->checkRateLimit(RateLimitScope::RegisterIp->value, $ipIdentifier);
        if (!$decision->allowed) {
            return HttpSupport::rateLimitedResponse($response, $decision->retryAfterSeconds);
        }

        // Every gated claim attempt counts against the register IP
        // bucket, including invalid addresses, so address probing
        // cannot repeat without progressive delay.
        $this->http->recordRateLimitFailure(RateLimitScope::RegisterIp->value, $ipIdentifier);

        $email = mb_strtolower(trim(HttpSupport::stringValue($values, 'email')));
        if (
            $email === ''
            || mb_strlen($email) > 254
            || filter_var($email, FILTER_VALIDATE_EMAIL) === false
        ) {
            if ($this->wantsHtml($request)) {
                return $this->renderClaimForm($request, $response, $email, 'Enter a valid email address.');
            }

            return HttpSupport::jsonResponse($response, 400, ['error' => 'invalid_email']);
        }

        $this->cmsAccounts->ensureForAccount($session->accountId, CmsAccountSource::Claim);
        $this->cmsAccounts->savePendingEmail($session->accountId, $email);

        if ($this->tokenRepository !== null) {
            $issued = $this->tokens->generate(TokenPurpose::EmailVerification);
            $tokenUsername = (string) $session->accountId;
            if ($this->accounts !== null) {
                $account = $this->accounts->findById($session->accountId);
                if ($account !== null) {
                    $tokenUsername = Srp6Verifier::asciiUpperOnlyLatin($account->username);
                }
            }

            $storedPending = $this->cmsAccounts->findByAccountId($session->accountId)->pendingEmail ?? $email;
            $this->tokenRepository->replaceActive(
                $tokenUsername,
                TokenPurpose::EmailVerification,
                $issued->tokenHash,
                $issued->expiresAt,
                $storedPending,
            );
            $this->sendVerificationEmail($storedPending, $issued->rawToken);
        }

        // A browser form lands on a neutral page: it never says
        // whether the address was accepted, matching registration.
        if ($this->wantsHtml($request)) {
            return $this->pages->renderPublicPage($request, $response, 'auth/message.twig', [
                'heading' => 'Check your email',
                'message' => 'If that address is valid, a verification link is on its way. Open it to unlock your account tools.',
            ]);
        }

        return HttpSupport::jsonResponse($response, 200, ['status' => 'ok']);
    }

    private function wantsHtml(ServerRequestInterface $request): bool
    {
        return str_contains($request->getHeaderLine('Accept'), 'text/html');
    }

    private function renderClaimForm(
        ServerRequestInterface $request,
        ResponseInterface $response,
        string $email,
        string $error,
    ): ResponseInterface {
        return $this->pages->renderAuthPage($request, $response, 'auth/claim.twig', [
            'email' => $email,
            'error' => $error,
            'csrf_token' => $this->http->sessionCsrfTokenFromRequest($request),
        ]);
    }

    private function sessionFromRequest(ServerRequestInterface $request): ?SessionRecord
    {
        $token = $this->http->sessionTokenFromRequest($request);
        if ($token === '') {
            return null;
        }

        return $this->sessions->find($token);
    }

    private function isVerified(?CmsAccountRecord $record): bool
    {
        return $record !== null && $record->emailVerifiedAt !== null;
    }

    private function sendVerificationEmail(string $recipient, string $rawToken): void
    {
        try {
            $this->mailer->send(
                $this->authMail?->verification($recipient, $rawToken)
                    ?? new OutgoingEmail(
                        to: $recipient,
                        subject: 'Verify your email address',
                        textBody: 'Verify your email address by opening this link: '
                            . $this->emailLinks->verifyEmailUrl($rawToken),
                    ),
            );
        } catch (MailDeliveryException|InvalidArgumentException $e) {
            // Best-effort: the pending address and token already
            // persist, and a mail failure must not change the answer.
            // The class alone is logged so a silent failure stays
            // diagnosable without recording the address.
            error_log('Claim verification mail failed: ' . $e::class);
        }
    }
}
