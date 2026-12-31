<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth;

/**
 * Extra web rules on top of the SRP6 limits (user max 17, password
 * max 16 chars). Register and reset only. Main points:
 * password needs 12+ chars. No colon in user or password, because
 * the hash joins them with a colon. No control characters.
 * Breach check runs last and fails open if the lookup is down:
 * an outage must not reject people. Login does not use this.
 */
final class PasswordPolicy
{
    public const int USERNAME_MAX_CODE_POINTS = Srp6Verifier::USERNAME_MAX_CODE_POINTS;

    public const int PASSWORD_MIN_CODE_POINTS = 12;

    public const int PASSWORD_MAX_CODE_POINTS = Srp6Verifier::PASSWORD_MAX_CODE_POINTS;

    public function __construct(
        private readonly ?BreachPasswordChecker $breachChecker = null,
    ) {
    }

    public function validate(string $username, string $password): CredentialShapeResult
    {
        return $this->validateShape($username, $password, true);
    }

    public function validateUsername(string $username): CredentialShapeResult
    {
        $usernameViolations = [
            CredentialShapeViolation::UsernameEmpty,
            CredentialShapeViolation::UsernameTooLong,
            CredentialShapeViolation::UsernameInvalidUtf8,
            CredentialShapeViolation::UsernameForbiddenCharacter,
        ];

        return $this->onlyViolations($this->validateShape($username, 'x', false), $usernameViolations);
    }

    public function validatePassword(string $password): CredentialShapeResult
    {
        $passwordViolations = [
            CredentialShapeViolation::PasswordEmpty,
            CredentialShapeViolation::PasswordTooLong,
            CredentialShapeViolation::PasswordInvalidUtf8,
            CredentialShapeViolation::PasswordTooShort,
            CredentialShapeViolation::PasswordForbiddenCharacter,
            CredentialShapeViolation::PasswordBreached,
        ];

        return $this->onlyViolations($this->validateShape('x', $password, true), $passwordViolations);
    }

    private function validateShape(string $username, string $password, bool $screenBreach): CredentialShapeResult
    {
        $violations = Srp6Verifier::validateCredentialsShape($username, $password)->violations;

        $webViolations = [
            self::usernameForbiddenViolation($username),
            self::passwordForbiddenViolation($password),
            self::passwordTooShortViolation($password),
            $screenBreach ? $this->breachViolation($password) : null,
        ];

        foreach ($webViolations as $violation) {
            if ($violation !== null && !in_array($violation, $violations, true)) {
                $violations[] = $violation;
            }
        }

        return new CredentialShapeResult($violations);
    }

    private static function usernameForbiddenViolation(string $username): ?CredentialShapeViolation
    {
        if (self::isValidUtf8($username) && self::containsForbiddenCharacter($username)) {
            return CredentialShapeViolation::UsernameForbiddenCharacter;
        }

        return null;
    }

    private static function passwordForbiddenViolation(string $password): ?CredentialShapeViolation
    {
        if (self::isValidUtf8($password) && self::containsForbiddenCharacter($password)) {
            return CredentialShapeViolation::PasswordForbiddenCharacter;
        }

        return null;
    }

    private static function passwordTooShortViolation(string $password): ?CredentialShapeViolation
    {
        if (
            self::isValidUtf8($password)
            && $password !== ''
            && mb_strlen($password, 'UTF-8') < self::PASSWORD_MIN_CODE_POINTS
        ) {
            return CredentialShapeViolation::PasswordTooShort;
        }

        return null;
    }

    private function breachViolation(string $password): ?CredentialShapeViolation
    {
        if (
            $this->breachChecker === null
            || $password === ''
            || !self::isValidUtf8($password)
        ) {
            return null;
        }

        return $this->breachChecker->isBreached($password)
            ? CredentialShapeViolation::PasswordBreached
            : null;
    }

    private static function isValidUtf8(string $value): bool
    {
        return mb_check_encoding($value, 'UTF-8');
    }

    private static function containsForbiddenCharacter(string $value): bool
    {
        return str_contains($value, ':') || preg_match('/\p{Cc}/u', $value) === 1;
    }

    /**
     * @param list<CredentialShapeViolation> $keep
     */
    private function onlyViolations(CredentialShapeResult $result, array $keep): CredentialShapeResult
    {
        $filtered = array_filter(
            $result->violations,
            static fn (CredentialShapeViolation $violation): bool => in_array($violation, $keep, true),
        );

        return new CredentialShapeResult(array_values($filtered));
    }
}
