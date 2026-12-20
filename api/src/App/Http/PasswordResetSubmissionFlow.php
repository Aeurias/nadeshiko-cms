<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Auth\AccountRepositoryInterface;
use App\Auth\GameAccountRecord;
use App\Auth\InvalidCredentialShapeException;
use App\Auth\PasswordPolicy;
use App\Auth\SecurityEventType;
use App\Auth\Srp6RegistrationData;
use App\Auth\Srp6Verifier;
use App\Auth\TokenPurpose;
use App\Auth\TokenRecord;
use App\Auth\TokenRepositoryInterface;
use App\Auth\TokenService;
use App\Mail\MailDeliveryException;
use App\Mail\MailerInterface;
use App\Mail\OutgoingEmail;
use App\Session\SessionService;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Password reset submission.
 *
 * A reset POST looks the record up by purpose plus token hash
 * (findActiveByHash), so the token-only reset form works without
 * posting a username. CSRF runs before Turnstile, and both run
 * before any repository call. The reset consume() call is the
 * gate: a false answer means the token was already spent, so the
 * new verifier is never saved.
 */
final class PasswordResetSubmissionFlow
{
    public function __construct(
        private readonly AccountRepositoryInterface $accounts,
        private readonly SessionService $sessions,
        private readonly PasswordPolicy $passwordPolicy,
        private readonly TokenService $tokens,
        private readonly ?TokenRepositoryInterface $tokenRepository,
        private readonly HttpSupport $http,
        private readonly MailerInterface $mailer,
        private readonly StoredEmailResolver $storedEmails,
        private readonly AuthSecurityEventRecorder $securityEvents,
    ) {
    }

    public function resetPassword(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $values = $this->http->formValues($request);
        $failure = $this->http->requireCsrfAndTurnstile($request, $response, $values, 'password-reset');
        if ($failure !== null) {
            return $failure;
        }

        $candidates = $this->resetCandidates($values);
        $record = $this->activeResetRecord($candidates['token']);
        if ($record === null) {
            return HttpSupport::jsonResponse($response, 400, ['error' => 'invalid_token']);
        }

        $passwordFailure = $this->passwordPolicyFailure($response, $values, $candidates['password']);
        if ($passwordFailure !== null) {
            return $passwordFailure;
        }

        $account = $this->accountForResetRecord($record);
        if ($account === null) {
            return HttpSupport::jsonResponse($response, 400, ['error' => 'invalid_token']);
        }

        $applyFailure = $this->applyPasswordReset($response, $record, $account, $candidates['password']);
        if ($applyFailure !== null) {
            return $applyFailure;
        }

        $this->sessions->destroyAllForAccount($account->id);
        $this->securityEvents->record(
            $account->id,
            Srp6Verifier::asciiUpperOnlyLatin($account->username),
            SecurityEventType::PasswordResetCompleted,
            null,
            $this->http->clientIp($request),
            HttpSupport::userAgent($request),
        );
        $this->sendPasswordChangedNotification(Srp6Verifier::asciiUpperOnlyLatin($account->username));

        return HttpSupport::jsonResponse($response, 200, ['status' => 'ok']);
    }

    /**
     * @param array<string, mixed> $values
     * @return array{token: string, password: string}
     */
    private function resetCandidates(array $values): array
    {
        $token = HttpSupport::stringValue($values, 'token');
        if ($token === '') {
            $token = HttpSupport::stringValue($values, 'reset_token');
        }

        $password = HttpSupport::stringValue($values, 'password');
        if ($password === '') {
            $password = HttpSupport::stringValue($values, 'new_password');
        }

        return ['token' => $token, 'password' => $password];
    }

    private function activeResetRecord(string $rawToken): ?TokenRecord
    {
        $repository = $this->tokenRepository;
        if ($rawToken === '' || $repository === null) {
            return null;
        }

        $record = $repository->findActiveByHash(
            TokenPurpose::PasswordReset,
            $this->tokens->hash($rawToken),
        );
        if ($record === null || !$this->tokens->verify($rawToken, $record->tokenHash, $record->expiresAt)) {
            return null;
        }

        return $record;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function passwordPolicyFailure(
        ResponseInterface $response,
        array $values,
        string $password,
    ): ?ResponseInterface {
        $shape = $this->passwordPolicy->validatePassword($password);
        if (!$shape->isValid()) {
            return HttpSupport::jsonResponse($response, 400, [
                'error' => 'invalid_password',
                'violations' => HttpSupport::violationCodes($shape->violations),
            ]);
        }

        if ($this->http->confirmationMismatch($values, $password)) {
            return HttpSupport::jsonResponse($response, 400, ['error' => 'password_confirmation_mismatch']);
        }

        return null;
    }

    private function accountForResetRecord(TokenRecord $record): ?GameAccountRecord
    {
        return $this->accounts->findByUsername(
            Srp6Verifier::asciiUpperOnlyLatin($record->username),
        );
    }

    private function registrationForReset(GameAccountRecord $account, string $password): ?Srp6RegistrationData
    {
        try {
            return Srp6Verifier::makeRegistrationData($account->username, $password);
        } catch (InvalidCredentialShapeException) {
            return null;
        }
    }

    private function applyPasswordReset(
        ResponseInterface $response,
        TokenRecord $record,
        GameAccountRecord $account,
        string $password,
    ): ?ResponseInterface {
        $registration = $this->registrationForReset($account, $password);
        if ($registration === null) {
            return HttpSupport::jsonResponse($response, 400, [
                'error' => 'invalid_password',
                'violations' => [],
            ]);
        }

        if (!$this->consumeTokenAndSaveVerifier($record, $account, $registration)) {
            return HttpSupport::jsonResponse($response, 400, ['error' => 'invalid_token']);
        }

        return null;
    }

    private function consumeTokenAndSaveVerifier(
        TokenRecord $record,
        GameAccountRecord $account,
        Srp6RegistrationData $registration,
    ): bool {
        $repository = $this->tokenRepository;
        if ($repository === null || !$repository->consume($record->id)) {
            return false;
        }

        if (!$this->accounts->saveVerifierIfUnchanged(
            $account->id,
            $account->salt,
            $account->verifier,
            $registration->salt,
            $registration->verifier,
        )) {
            return false;
        }

        // The password is new, so any other reset link for the
        // same account is useless and must not stay usable.
        $repository->deleteActiveForUsername(
            Srp6Verifier::asciiUpperOnlyLatin($account->username),
            TokenPurpose::PasswordReset,
        );

        return true;
    }

    /**
     * Tells the stored address that the password changed. Runs
     * only after the new verifier is saved and every session is
     * revoked. Best-effort: a mail failure never changes the
     * identical generic answer.
     */
    private function sendPasswordChangedNotification(string $canonicalUsername): void
    {
        $recipient = $this->storedEmails->resolve($canonicalUsername);
        if ($recipient === '') {
            return;
        }

        try {
            $this->mailer->send(new OutgoingEmail(
                to: $recipient,
                subject: 'Your password was changed',
                textBody: 'Your password was changed.'
                    . "\n\n"
                    . 'If you did not ask for this change, change your password straight away and contact support.',
            ));
        } catch (MailDeliveryException|InvalidArgumentException) {
            // Best-effort: the reset already completed, and a mail
            // failure must not change the answer.
        }
    }
}
