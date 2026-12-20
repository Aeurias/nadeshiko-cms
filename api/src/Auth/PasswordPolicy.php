<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth;

/**
 * Web credential policy, layered on the AzerothCore shape limits.
 *
 * The SRP6 shape limits come from Srp6Verifier: username 1 to 17
 * code points, password 1 to 16 code points, valid UTF-8 throughout.
 * On top of that shape, this web policy requires:
 *
 * - a password of at least 12 code points (register and reset only;
 *   login verifies through Srp6Verifier directly, so legacy accounts
 *   with shorter passwords can still sign in);
 * - no ':' in the username or the password, because the SRP6 hash
 *   input is UPPER(username) . ':' . UPPER(password) and a colon in
 *   either half makes credential pairs ambiguous;
 * - no control characters (Unicode category Cc, including DEL) in
 *   the username or the password, which clients may normalise
 *   differently across the web/game boundary.
 *
 * The web rules report dedicated cases: PasswordTooShort for the
 * length floor and the ForbiddenCharacter cases for ':' or control
 * characters in each field.
 *
 * An optional BreachPasswordChecker adds breached-password
 * screening for register and reset only. It runs after the shape
 * rules for every non-empty password with valid UTF-8, whatever
 * its length, and reports PasswordBreached last. Screening adds
 * a range request for the password's hash prefix when a checker
 * is injected, and fails open when the range service is
 * unavailable, so an outage never rejects an otherwise valid
 * password. Login stays untouched: it verifies through
 * Srp6Verifier directly and never applies this policy.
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
