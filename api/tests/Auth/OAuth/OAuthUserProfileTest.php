<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth\OAuth;

use App\Auth\OAuth\OAuthUserProfile;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class OAuthUserProfileTest extends TestCase
{
    public function testTrimsAndNormalisesValues(): void
    {
        $profile = new OAuthUserProfile(' sub-123 ', ' User@Example.COM ', '  Alice Example  ');

        self::assertSame('sub-123', $profile->providerUserId);
        self::assertSame('user@example.com', $profile->email);
        self::assertSame('Alice Example', $profile->displayName);
    }

    public function testEmptyNullableValuesBecomeNull(): void
    {
        $profile = new OAuthUserProfile('sub-123', '  ', '');

        self::assertNull($profile->email);
        self::assertNull($profile->displayName);
    }

    public function testInvalidEmailBecomesNull(): void
    {
        $profile = new OAuthUserProfile('sub-123', 'not-an-email-address', null);

        self::assertNull($profile->email);
    }

    public function testEmptyProviderUserIdThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new OAuthUserProfile('   ', null, null);
    }

    public function testLongDisplayNameIsCappedInCodePoints(): void
    {
        $profile = new OAuthUserProfile('sub-123', null, str_repeat('é', 300));

        self::assertSame(255, mb_strlen($profile->displayName ?? '', 'UTF-8'));
    }

    public function testEmailAtTheLengthLimitIsKept(): void
    {
        $email = $this->validEmailOfLength(254);

        $profile = new OAuthUserProfile('sub-123', $email, null);

        self::assertSame($email, $profile->email);
    }

    public function testOverlongEmailIsRejectedInsteadOfTruncated(): void
    {
        $email = $this->validEmailOfLength(254);

        $profile = new OAuthUserProfile('sub-123', $email . 'x', null);

        self::assertNull(
            $profile->email,
            'Truncating would turn an overlong address into a different valid mailbox.',
        );
    }

    private function validEmailOfLength(int $length): string
    {
        $local = str_repeat('a', 64);
        $domain = str_repeat('b', 63) . '.' . str_repeat('c', 63) . '.' . str_repeat('d', $length - 64 - 1 - 63 - 1 - 63 - 1);

        return $local . '@' . $domain;
    }
}
