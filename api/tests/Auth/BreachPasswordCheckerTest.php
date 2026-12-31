<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Auth;

use App\Auth\BreachPasswordChecker;
use Closure;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionFunction;
use ReflectionMethod;
use RuntimeException;

final class BreachPasswordCheckerTest extends TestCase
{
    public function testBreachedSuffixIsDetectedCaseInsensitively(): void
    {
        $password = 'password123';
        $seenUrl = null;
        $transport = static function (string $url) use ($password, &$seenUrl): string {
            $seenUrl = $url;

            // Lowercase suffix: the comparison must ignore case.
            return strtolower(self::suffixFor($password)) . ':1234';
        };
        $checker = new BreachPasswordChecker($transport, self::fixedClock());

        self::assertTrue($checker->isBreached($password));
        self::assertSame(
            'https://api.pwnedpasswords.com/range/' . substr(strtoupper(sha1($password)), 0, 5),
            $seenUrl,
        );
    }

    public function testNonMatchingSuffixesAreNotBreached(): void
    {
        $checker = new BreachPasswordChecker(
            static fn (string $url): string => self::otherSuffixLine() . ':99' . "\r\n" . self::suffixFor('password123') . ':0',
        );

        self::assertFalse($checker->isBreached('password123'));
    }

    public function testTransportFailureFailsOpen(): void
    {
        $nullTransportChecker = new BreachPasswordChecker(
            static fn (string $url): ?string => null,
        );
        self::assertFalse($nullTransportChecker->isBreached('password123'));

        $emptyTransportChecker = new BreachPasswordChecker(
            static fn (string $url): string => '',
        );
        self::assertFalse($emptyTransportChecker->isBreached('password123'));
    }

    public function testTransportExceptionFailsOpen(): void
    {
        $checker = new BreachPasswordChecker(
            static fn (string $url): ?string => throw new RuntimeException('transport unavailable'),
        );

        self::assertFalse($checker->isBreached('password123'));
    }

    public function testMalformedBodyFailsOpen(): void
    {
        $checker = new BreachPasswordChecker(
            static fn (string $url): string => 'this is not a range response',
        );

        self::assertFalse($checker->isBreached('password123'));
    }

    public function testEmptyPasswordMakesNoTransportCall(): void
    {
        $calls = 0;
        $checker = new BreachPasswordChecker(
            static function (string $url) use (&$calls): string {
                $calls++;

                return self::suffixFor('password123') . ':1';
            },
        );

        self::assertFalse($checker->isBreached(''));
        self::assertSame(0, $calls);
    }

    public function testSuccessfulFetchIsCachedPerPrefix(): void
    {
        // Both candidates share the first five SHA-1 hex characters (551fb).
        $first = 'cache-prefix-candidate-77';
        $second = 'cache-prefix-candidate-124';
        self::assertSame(
            substr(sha1($first), 0, 5),
            substr(sha1($second), 0, 5),
        );

        $calls = 0;
        $checker = new BreachPasswordChecker(
            static function (string $url) use ($first, &$calls): string {
                $calls++;

                return self::suffixFor($first) . ':7';
            },
            self::fixedClock(),
        );

        self::assertTrue($checker->isBreached($first));
        self::assertTrue($checker->isBreached($first));
        // A different password with the same prefix reuses the cached set:
        // its suffix is absent, so it is not reported as breached.
        self::assertFalse($checker->isBreached($second));

        self::assertSame(1, $calls);
    }

    public function testCacheExpiresAfterTheTtl(): void
    {
        $now = new DateTimeImmutable('2026-01-01 00:00:00', new DateTimeZone('UTC'));
        $clock = static function () use (&$now): DateTimeImmutable {
            return $now;
        };

        $calls = 0;
        $checker = new BreachPasswordChecker(
            static function (string $url) use (&$calls): string {
                $calls++;

                return self::suffixFor('password123') . ':3';
            },
            $clock,
            300,
        );

        $readCalls = static function () use (&$calls): int {
            return $calls;
        };

        self::assertTrue($checker->isBreached('password123'));
        self::assertTrue($checker->isBreached('password123'));
        self::assertSame(1, $readCalls());

        $now = $now->add(new DateInterval('PT301S'));

        self::assertTrue($checker->isBreached('password123'));
        self::assertSame(2, $readCalls());
    }

    public function testNegativeCacheTtlIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new BreachPasswordChecker(static fn (string $url): string => '', null, -1);
    }

    public function testZeroCacheTtlIsAllowedAndDisablesCaching(): void
    {
        $calls = 0;
        $checker = new BreachPasswordChecker(
            static function (string $url) use (&$calls): string {
                $calls++;

                return self::suffixFor('password123') . ':1';
            },
            self::fixedClock(),
            0,
        );

        self::assertTrue($checker->isBreached('password123'));
        self::assertTrue($checker->isBreached('password123'));

        self::assertSame(2, $calls);
    }

    public function testCacheEvictsAtExactlyTheEntryCap(): void
    {
        /** @var array<string, int> $callsByPrefix */
        $callsByPrefix = [];
        $checker = new BreachPasswordChecker(
            static function (string $url) use (&$callsByPrefix): string {
                $prefix = substr($url, strlen(BreachPasswordChecker::RANGE_URL_PREFIX));
                $callsByPrefix[$prefix] = ($callsByPrefix[$prefix] ?? 0) + 1;

                return str_repeat('A', 35) . ':1';
            },
            self::fixedClock(),
        );

        $firstPassword = 'eviction-first';
        $checker->isBreached($firstPassword);

        /** @var array<string, true> $usedPrefixes */
        $usedPrefixes = [self::prefixFor($firstPassword) => true];
        for ($i = 0; count($usedPrefixes) < 1024; $i++) {
            $password = 'eviction-fill-' . $i;
            $prefix = self::prefixFor($password);
            if (isset($usedPrefixes[$prefix])) {
                continue;
            }

            $usedPrefixes[$prefix] = true;
            $checker->isBreached($password);
        }

        // The cache is exactly full, so this fetch must evict the oldest entry.
        $checker->isBreached(self::unusedPassword($usedPrefixes, 'eviction-trigger-'));
        $checker->isBreached($firstPassword);

        self::assertSame(2, $callsByPrefix[self::prefixFor($firstPassword)]);
    }

    public function testRangeLineWithNonDigitCountIsIgnored(): void
    {
        // '12abc' casts to a positive int but is not a valid count.
        $checker = new BreachPasswordChecker(
            static fn (string $url): string => self::suffixFor('password123') . ':12abc',
            self::fixedClock(),
        );

        self::assertFalse($checker->isBreached('password123'));
    }

    public function testWhitespaceAroundSuffixAndCountIsTolerated(): void
    {
        $checker = new BreachPasswordChecker(
            static fn (string $url): string => ' ' . self::suffixFor('password123') . ' : 5 ',
            self::fixedClock(),
        );

        self::assertTrue($checker->isBreached('password123'));
    }

    public function testParsedCountsAreIntegers(): void
    {
        $parse = new ReflectionMethod(BreachPasswordChecker::class, 'parseRangeBody');
        $suffix = self::suffixFor('password123');

        self::assertSame([$suffix => 5], $parse->invoke(null, $suffix . ':5'));
    }

    public function testMalformedLineDoesNotStopLaterValidLines(): void
    {
        $checker = new BreachPasswordChecker(
            static fn (string $url): string => "this line has no count separator\r\n" . self::suffixFor('password123') . ':5',
            self::fixedClock(),
        );

        self::assertTrue($checker->isBreached('password123'));
    }

    public function testInvalidSuffixOrCountDoesNotStopLaterValidLines(): void
    {
        $checker = new BreachPasswordChecker(
            static fn (string $url): string => ":12\r\n" . 'ABCDE:not-a-count' . "\r\n" . self::suffixFor('password123') . ':5',
            self::fixedClock(),
        );

        self::assertTrue($checker->isBreached('password123'));
    }

    public function testNonStringTransportBodyFailsOpen(): void
    {
        $transport = (new ReflectionFunction(static fn (string $url) => 123))->getClosure();
        $checker = new BreachPasswordChecker($transport, self::fixedClock());

        self::assertFalse($checker->isBreached('password123'));
    }

    public function testMalformedBodyDoesNotOccupyACacheSlot(): void
    {
        /** @var array<string, int> $callsByPrefix */
        $callsByPrefix = [];
        $malformedPrefix = '';
        $checker = new BreachPasswordChecker(
            static function (string $url) use (&$callsByPrefix, &$malformedPrefix): string {
                $prefix = substr($url, strlen(BreachPasswordChecker::RANGE_URL_PREFIX));
                $callsByPrefix[$prefix] = ($callsByPrefix[$prefix] ?? 0) + 1;

                return $prefix === $malformedPrefix ? 'this is not a range response' : str_repeat('A', 35) . ':1';
            },
            self::fixedClock(),
        );

        $firstCandidate = 'uncached-first';
        $checker->isBreached($firstCandidate);

        /** @var array<string, true> $usedPrefixes */
        $usedPrefixes = [self::prefixFor($firstCandidate) => true];
        for ($i = 0; count($usedPrefixes) < 1024; $i++) {
            $password = 'uncached-fill-' . $i;
            $prefix = self::prefixFor($password);
            if (isset($usedPrefixes[$prefix])) {
                continue;
            }

            $usedPrefixes[$prefix] = true;
            $checker->isBreached($password);
        }

        $malformedPassword = self::unusedPassword($usedPrefixes, 'uncached-malformed-');
        $malformedPrefix = self::prefixFor($malformedPassword);
        $checker->isBreached($malformedPassword);

        // The malformed fetch must not evict the oldest cached entry.
        $checker->isBreached($firstCandidate);
        self::assertSame(1, $callsByPrefix[self::prefixFor($firstCandidate)]);
    }

    public function testFailedFetchIsNotCached(): void
    {
        $calls = 0;
        $checker = new BreachPasswordChecker(
            static function (string $url) use (&$calls): ?string {
                $calls++;

                return $calls === 1 ? null : self::suffixFor('password123') . ':5';
            },
            self::fixedClock(),
        );

        self::assertFalse($checker->isBreached('password123'));
        self::assertTrue($checker->isBreached('password123'));

        self::assertSame(2, $calls);
    }

    public function testEvictionKeepsNumericPrefixEntriesReachable(): void
    {
        /** @var array<int|string, int> $callsByPrefix */
        $callsByPrefix = [];
        $checker = new BreachPasswordChecker(
            static function (string $url) use (&$callsByPrefix): string {
                $prefix = substr($url, strlen(BreachPasswordChecker::RANGE_URL_PREFIX));
                $callsByPrefix[$prefix] = ($callsByPrefix[$prefix] ?? 0) + 1;

                return str_repeat('A', 35) . ':1';
            },
            self::fixedClock(),
        );

        $digitPrefixPassword = self::passwordWithDigitOnlyPrefix();
        $stringPrefixPassword = 'password123';
        self::assertNotSame(
            self::prefixFor($stringPrefixPassword),
            self::prefixFor($digitPrefixPassword),
        );

        $checker->isBreached($stringPrefixPassword);
        $checker->isBreached($digitPrefixPassword);

        /** @var array<int|string, true> $usedPrefixes */
        $usedPrefixes = [
            self::prefixFor($stringPrefixPassword) => true,
            self::prefixFor($digitPrefixPassword) => true,
        ];
        $filled = count($usedPrefixes);
        for ($i = 0; $filled < 1024; $i++) {
            $password = 'cache-fill-' . $i;
            $prefix = self::prefixFor($password);
            if (isset($usedPrefixes[$prefix])) {
                continue;
            }

            $usedPrefixes[$prefix] = true;
            $checker->isBreached($password);
            $filled++;
        }

        $trigger = self::unusedPassword($usedPrefixes, 'cache-trigger-');
        $checker->isBreached($trigger);
        $checker->isBreached($digitPrefixPassword);

        self::assertSame(1, $callsByPrefix[self::prefixFor($digitPrefixPassword)]);
    }

    /**
     * @param array<int|string, true> $usedPrefixes
     */
    private static function unusedPassword(array $usedPrefixes, string $stem): string
    {
        for ($i = 0; $i < 100000; $i++) {
            $password = $stem . $i;
            if (!isset($usedPrefixes[self::prefixFor($password)])) {
                return $password;
            }
        }

        throw new RuntimeException('No unused SHA-1 prefix found.');
    }

    private static function passwordWithDigitOnlyPrefix(): string
    {
        for ($i = 0; $i < 100000; $i++) {
            $password = 'digit-prefix-' . $i;
            $prefix = self::prefixFor($password);
            if (preg_match('/\A\d{5}\z/', $prefix) === 1 && (int) $prefix !== 0) {
                return $password;
            }
        }

        throw new RuntimeException('No digit-only SHA-1 prefix found.');
    }

    private static function prefixFor(string $password): string
    {
        return substr(strtoupper(sha1($password)), 0, 5);
    }

    private static function suffixFor(string $password): string
    {
        return substr(strtoupper(sha1($password)), 5);
    }

    private static function otherSuffixLine(): string
    {
        $suffix = self::suffixFor('password123');

        return $suffix === str_repeat('A', 35) ? str_repeat('B', 35) : str_repeat('A', 35);
    }

    /**
     * @return Closure(): DateTimeImmutable
     */
    private static function fixedClock(): Closure
    {
        return static fn (): DateTimeImmutable => new DateTimeImmutable(
            '2026-01-01 00:00:00',
            new DateTimeZone('UTC'),
        );
    }
}
