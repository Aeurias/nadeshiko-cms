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
use App\Auth\InvalidCredentialShapeException;
use App\Auth\PasswordPolicy;
use App\Auth\Srp6Verifier;
use App\Auth\TokenPurpose;
use App\Auth\TokenRepositoryInterface;
use App\Auth\TokenService;
use App\Mail\AuthMailComposer;
use App\Mail\EmailTokenLinkFactory;
use App\Mail\MailDeliveryException;
use App\Mail\MailerInterface;
use App\Mail\OutgoingEmail;
use App\RateLimit\RateLimitScope;
use Closure;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * Registration submission.
 *
 * Account creation sits behind the $createAccount seam: (canonical
 * username, salt, verifier) in, new account id out. Registration
 * without the seam answers 503 rather than pretending an account
 * exists.
 *
 * CSRF runs before Turnstile, and both run before any repository
 * call. A valid posted email is persisted on the new account;
 * verification mail is addressed only to that stored address
 * resolved through the StoredEmailResolver, never to a
 * request-supplied address at send time. With no lookup (or no
 * stored email) no mail is sent.
 */
final class RegistrationFlow
{
    /**
     * @var null|Closure(string, string, string): int
     */
    private readonly ?Closure $createAccount;

    private readonly RegistrationResponses $responses;

    /**
     * @param null|Closure(string, string, string): int $createAccount
     */
    public function __construct(
        private readonly AccountRepositoryInterface $accounts,
        private readonly PasswordPolicy $passwordPolicy,
        private readonly TokenService $tokens,
        private readonly ?TokenRepositoryInterface $tokenRepository,
        ?Closure $createAccount,
        private readonly HttpSupport $http,
        private readonly MailerInterface $mailer,
        private readonly EmailTokenLinkFactory $emailLinks,
        private readonly StoredEmailResolver $storedEmails,
        private readonly ?CmsAccountRepositoryInterface $cmsAccounts,
        private readonly ?AuthPageRenderer $pages = null,
        private readonly ?AuthMailComposer $authMail = null,
        /** @var null|Closure(): bool */
        private readonly ?Closure $registrationEnabled = null,
    ) {
        $this->createAccount = $createAccount;
        $this->responses = new RegistrationResponses($pages);
    }

    public function register(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        if ($this->registrationEnabled !== null && !($this->registrationEnabled)()) {
            if ($this->responses->wantsHtml($request)) {
                return $this->responses->renderForm(
                    $request,
                    $response,
                    [],
                    [],
                    'Registration is closed right now. Please try again later.',
                );
            }

            return HttpSupport::jsonResponse($response, 403, ['error' => 'registration_disabled']);
        }

        $values = $this->http->formValues($request);
        $failure = $this->http->requireCsrfAndTurnstile($request, $response, $values, 'register');
        if ($failure !== null) {
            // A browser form gets the page back with a fresh token
            // instead of a raw JSON line, whether the form had
            // expired or the security check failed.
            if ($failure->getStatusCode() === 400 && $this->responses->wantsHtml($request)) {
                return $this->responses->renderForm(
                    $request,
                    $response,
                    $values,
                    [],
                    'The form expired or the security check failed. Please try again.',
                );
            }

            return $failure;
        }

        $clientIp = $this->http->clientIp($request);
        $ipIdentifier = HttpSupport::rateLimitIpIdentifier($clientIp);
        $ipDecision = $this->http->checkRateLimit(RateLimitScope::RegisterIp->value, $ipIdentifier);
        if (!$ipDecision->allowed) {
            return HttpSupport::rateLimitedResponse($response, $ipDecision->retryAfterSeconds);
        }

        $username = HttpSupport::stringValue($values, 'username');
        $password = HttpSupport::stringValue($values, 'password');
        $shape = $this->passwordPolicy->validate($username, $password);
        if (!$shape->isValid()) {
            $this->http->recordRateLimitFailure(RateLimitScope::RegisterIp->value, $ipIdentifier);

            return $this->responses->shapeFailure($request, $response, $values, $shape->violations);
        }

        if ($this->http->confirmationMismatch($values, $password)) {
            $this->http->recordRateLimitFailure(RateLimitScope::RegisterIp->value, $ipIdentifier);

            if ($this->responses->wantsHtml($request)) {
                return $this->responses->renderForm($request, $response, $values, [
                    'password_confirmation' => 'The two passwords do not match.',
                ]);
            }

            return HttpSupport::jsonResponse($response, 400, ['error' => 'password_confirmation_mismatch']);
        }

        $canonicalUsername = Srp6Verifier::asciiUpperOnlyLatin($username);
        if ($this->accounts->findByUsername($canonicalUsername) !== null) {
            $this->http->recordRateLimitFailure(RateLimitScope::RegisterIp->value, $ipIdentifier);

            // Answer exactly as a successful registration would,
            // so the response cannot enumerate existing accounts.
            // No account, token or mail is created; the discarded
            // registration-data work mirrors the success path cost.
            try {
                Srp6Verifier::makeRegistrationData($canonicalUsername, $password);
            } catch (InvalidCredentialShapeException) {
                // Shape was validated above; discard either way.
            }

            return $this->responses->accepted($request, $response);
        }

        if ($this->createAccount === null) {
            return HttpSupport::jsonResponse($response, 503, ['error' => 'registration_unavailable']);
        }

        try {
            $registration = Srp6Verifier::makeRegistrationData($canonicalUsername, $password);
        } catch (InvalidCredentialShapeException) {
            $this->http->recordRateLimitFailure(RateLimitScope::RegisterIp->value, $ipIdentifier);

            return $this->responses->shapeFailure($request, $response, $values, []);
        }

        $accountId = ($this->createAccount)($canonicalUsername, $registration->salt, $registration->verifier);
        $persistedEmail = $this->persistPostedEmail($accountId, $values);
        $this->seedCmsAccount($accountId, $persistedEmail);

        if ($this->tokenRepository !== null) {
            $issued = $this->tokens->generate(TokenPurpose::EmailVerification);
            $this->tokenRepository->replaceActive(
                $canonicalUsername,
                TokenPurpose::EmailVerification,
                $issued->tokenHash,
                $issued->expiresAt,
                $persistedEmail,
            );
            $this->sendVerificationEmail($canonicalUsername, $issued->rawToken);
        }

        // Every completed registration counts against the IP bucket.
        // Recording a success here would erase the counter and let one
        // address create accounts without any progressive delay.
        $this->http->recordRateLimitFailure(RateLimitScope::RegisterIp->value, $ipIdentifier);

        return $this->responses->accepted($request, $response);
    }

    private function sendVerificationEmail(string $canonicalUsername, string $rawToken): void
    {
        $recipient = $this->storedEmails->resolve($canonicalUsername);
        if ($recipient === '') {
            return;
        }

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
        } catch (MailDeliveryException|InvalidArgumentException) {
            // Best-effort: the account and token already persist, and
            // a mail failure must not change the registration answer.
        }
    }

    /**
     * Persist a valid posted email on the new account so verification
     * and recovery mail can be addressed to the stored address. The
     * posted address is never used as a recipient directly: mail goes
     * through the stored-email lookup after this write.
     *
     * @param array<string, mixed> $values
     */
    private function persistPostedEmail(int $accountId, array $values): ?string
    {
        $email = trim(HttpSupport::stringValue($values, 'email'));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        try {
            $this->accounts->saveEmail($accountId, $email);
        } catch (Throwable) {
            // Registration already succeeded; a failed email write
            // leaves mail undeliverable rather than failing signup.
            return null;
        }

        return $email;
    }

    /**
     * Best-effort CMS account seeding for a new game account. The
     * registration answer never changes when CMS storage fails.
     */
    private function seedCmsAccount(int $accountId, ?string $persistedEmail): void
    {
        if ($this->cmsAccounts === null) {
            return;
        }

        try {
            $this->cmsAccounts->ensureForAccount($accountId, CmsAccountSource::Registration);
            if ($persistedEmail !== null) {
                $this->cmsAccounts->savePendingEmail($accountId, mb_strtolower($persistedEmail));
            }
        } catch (Throwable) {
            // Best-effort: the game account and token already persist.
        }
    }
}
