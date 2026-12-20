<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth;

use App\Auth\BreachPasswordChecker;
use App\Auth\CredentialShapeViolation;
use App\Auth\PasswordPolicy;
use PHPUnit\Framework\TestCase;

final class PasswordPolicyTest extends TestCase
{
    public function testValidShapePasses(): void
    {
        $policy = new PasswordPolicy();

        self::assertTrue($policy->validate('player_one', 'hunter22hunter')->isValid());
        self::assertTrue($policy->validateUsername('player_one')->isValid());
        self::assertTrue($policy->validatePassword('hunter22hunter')->isValid());
    }

    public function testOverLimitLengthsAreStructuredViolations(): void
    {
        $policy = new PasswordPolicy();
        $result = $policy->validate(str_repeat('a', 18), str_repeat('b', 17));

        self::assertSame(
            [CredentialShapeViolation::UsernameTooLong, CredentialShapeViolation::PasswordTooLong],
            $result->violations,
        );
    }

    public function testEmptyCredentialsAreStructuredViolations(): void
    {
        $policy = new PasswordPolicy();
        $result = $policy->validate('', '');

        self::assertSame(
            [CredentialShapeViolation::UsernameEmpty, CredentialShapeViolation::PasswordEmpty],
            $result->violations,
        );
    }

    public function testInvalidUtf8IsStructuredViolation(): void
    {
        $policy = new PasswordPolicy();

        self::assertTrue(
            $policy->validateUsername("\xFF\xFE")->has(CredentialShapeViolation::UsernameInvalidUtf8),
        );
        self::assertTrue(
            $policy->validatePassword("\xFF\xFE")->has(CredentialShapeViolation::PasswordInvalidUtf8),
        );
    }

    public function testFieldValidatorsOnlyReportTheirOwnField(): void
    {
        $policy = new PasswordPolicy();

        $usernameResult = $policy->validateUsername('');
        self::assertSame([CredentialShapeViolation::UsernameEmpty], $usernameResult->violations);

        $passwordResult = $policy->validatePassword('');
        self::assertSame([CredentialShapeViolation::PasswordEmpty], $passwordResult->violations);
    }

    public function testPasswordBelowTwelveCodePointsIsRejected(): void
    {
        $policy = new PasswordPolicy();

        self::assertFalse($policy->validatePassword('12345678901')->isValid());
        self::assertTrue(
            $policy->validatePassword('12345678901')->has(CredentialShapeViolation::PasswordTooShort),
        );
        self::assertFalse($policy->validatePassword('short')->isValid());
        self::assertTrue($policy->validate('player_one', '12345678901')->has(
            CredentialShapeViolation::PasswordTooShort,
        ));
        // Eleven multibyte code points are still below the minimum.
        self::assertFalse($policy->validatePassword(str_repeat('é', 11))->isValid());
    }

    public function testPasswordOfTwelveCodePointsIsAccepted(): void
    {
        $policy = new PasswordPolicy();

        self::assertTrue($policy->validatePassword('123456789012')->isValid());
        self::assertTrue($policy->validatePassword(str_repeat('é', 12))->isValid());
        self::assertTrue($policy->validate('player_one', '123456789012')->isValid());
    }

    public function testColonIsRejectedInUsernameAndPassword(): void
    {
        $policy = new PasswordPolicy();

        self::assertTrue(
            $policy->validateUsername('player:one')->has(CredentialShapeViolation::UsernameForbiddenCharacter),
        );
        self::assertFalse($policy->validateUsername('player:one')->isValid());
        self::assertTrue(
            $policy->validatePassword('pass:word1234')->has(CredentialShapeViolation::PasswordForbiddenCharacter),
        );
        self::assertFalse($policy->validatePassword('pass:word1234')->isValid());
        self::assertSame(
            [CredentialShapeViolation::UsernameForbiddenCharacter, CredentialShapeViolation::PasswordForbiddenCharacter],
            $policy->validate('player:one', 'pass:word1234')->violations,
        );
    }

    public function testControlCharactersAreRejectedInUsernameAndPassword(): void
    {
        $policy = new PasswordPolicy();

        foreach (["player\x01one", "player\x7Fone", "player\none", "player\tone"] as $username) {
            self::assertTrue(
                $policy->validateUsername($username)->has(CredentialShapeViolation::UsernameForbiddenCharacter),
            );
        }

        foreach (["pass\x01word1", "pass\x7Fword1", "pass\nword1", "pass\tword1"] as $password) {
            self::assertTrue(
                $policy->validatePassword($password)->has(CredentialShapeViolation::PasswordForbiddenCharacter),
            );
        }
    }

    public function testMultibyteCodePointsCountOnceEach(): void
    {
        $policy = new PasswordPolicy();

        self::assertTrue($policy->validateUsername(str_repeat('é', 17))->isValid());
        self::assertTrue($policy->validateUsername(str_repeat('é', 18))->has(
            CredentialShapeViolation::UsernameTooLong,
        ));
        self::assertTrue($policy->validatePassword(str_repeat('é', 16))->isValid());
        self::assertTrue($policy->validatePassword(str_repeat('é', 17))->has(
            CredentialShapeViolation::PasswordTooLong,
        ));
    }

    public function testBreachedPasswordIsRejectedWhenCheckerIsInjected(): void
    {
        $policy = new PasswordPolicy(self::breachedCheckerFor('password1234'));

        $result = $policy->validatePassword('password1234');

        self::assertFalse($result->isValid());
        self::assertTrue($result->has(CredentialShapeViolation::PasswordBreached));
        self::assertSame([CredentialShapeViolation::PasswordBreached], $result->violations);
        self::assertTrue($policy->validate('player_one', 'password1234')->has(
            CredentialShapeViolation::PasswordBreached,
        ));
    }

    public function testBreachedPasswordIsAcceptedWhenNoCheckerIsInjected(): void
    {
        $policy = new PasswordPolicy();

        self::assertTrue($policy->validatePassword('password1234')->isValid());
        self::assertTrue($policy->validate('player_one', 'password1234')->isValid());
    }

    public function testNonBreachedPasswordPassesWhenCheckerIsInjected(): void
    {
        $checker = new BreachPasswordChecker(
            static fn (string $url): string => str_repeat('A', 35) . ':12',
        );
        // The fixture suffix for this password must differ from the fake line.
        self::assertNotSame(str_repeat('A', 35), substr(strtoupper(sha1('hunter22hunter')), 5));

        $policy = new PasswordPolicy($checker);

        self::assertTrue($policy->validatePassword('hunter22hunter')->isValid());
    }

    public function testBreachedShortPasswordReportsTooShortBeforeBreached(): void
    {
        $policy = new PasswordPolicy(self::breachedCheckerFor('abc123'));

        self::assertSame(
            [CredentialShapeViolation::PasswordTooShort, CredentialShapeViolation::PasswordBreached],
            $policy->validatePassword('abc123')->violations,
        );
        self::assertSame(
            [CredentialShapeViolation::PasswordTooShort, CredentialShapeViolation::PasswordBreached],
            $policy->validate('player_one', 'abc123')->violations,
        );
    }

    public function testBreachCheckIsSkippedForInvalidUtf8AndEmptyPasswords(): void
    {
        $calls = 0;
        $checker = new BreachPasswordChecker(
            static function (string $url) use (&$calls): string {
                $calls++;

                return str_repeat('A', 35) . ':1';
            },
        );
        $policy = new PasswordPolicy($checker);

        $invalidResult = $policy->validatePassword("\xFF\xFE");
        self::assertTrue($invalidResult->has(CredentialShapeViolation::PasswordInvalidUtf8));
        self::assertFalse($invalidResult->has(CredentialShapeViolation::PasswordBreached));

        $emptyResult = $policy->validatePassword('');
        self::assertSame([CredentialShapeViolation::PasswordEmpty], $emptyResult->violations);

        self::assertSame(0, $calls);
    }

    public function testUsernameValidationDoesNotRunTheBreachCheck(): void
    {
        $calls = 0;
        $policy = new PasswordPolicy(new BreachPasswordChecker(
            static function (string $url) use (&$calls): string {
                $calls++;

                return str_repeat('A', 35) . ':1';
            },
        ));

        self::assertTrue($policy->validateUsername('player_one')->isValid());
        self::assertTrue(
            $policy->validateUsername('player:one')->has(CredentialShapeViolation::UsernameForbiddenCharacter),
        );

        self::assertSame(0, $calls);
    }

    private static function breachedCheckerFor(string $password): BreachPasswordChecker
    {
        $suffix = substr(strtoupper(sha1($password)), 5);

        return new BreachPasswordChecker(
            static fn (string $url): string => $suffix . ':42',
        );
    }
}
