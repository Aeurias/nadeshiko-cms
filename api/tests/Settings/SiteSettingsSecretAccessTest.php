<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Settings;

use App\Settings\SettingsDecryptionException;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class SiteSettingsSecretAccessTest extends SiteSettingsServiceTestCase
{
    public function testSecretValueRoundTrips(): void
    {
        $this->service->setSecret('smtp.password', 's3cret-value');

        self::assertSame('s3cret-value', $this->service->getSecret('smtp.password'));
        self::assertSame('s3cret-value', $this->service->getSecret('smtp.password', 'fallback'));
        self::assertTrue($this->service->has('smtp.password'));
    }

    public function testSecretIsStoredEncrypted(): void
    {
        $this->service->setSecret('smtp.password', 's3cret-value');

        $record = $this->repository->get('smtp.password');
        self::assertNotNull($record);
        self::assertTrue($record->isSecret);
        self::assertStringStartsWith('enc:v1:', $record->valueText);
        self::assertStringNotContainsString('s3cret-value', $record->valueText);
    }

    public function testResavingASecretRotatesTheCiphertext(): void
    {
        $this->service->setSecret('smtp.password', 's3cret-value');
        $first = $this->repository->get('smtp.password');
        self::assertNotNull($first);

        $this->service->setSecret('smtp.password', 's3cret-value');
        $second = $this->repository->get('smtp.password');
        self::assertNotNull($second);

        self::assertNotSame($first->valueText, $second->valueText);
        self::assertSame('s3cret-value', $this->service->getSecret('smtp.password'));
    }

    public function testAbsentSecretKeyReturnsTheDefault(): void
    {
        self::assertNull($this->service->getSecret('missing.secret'));
        self::assertSame('fallback', $this->service->getSecret('missing.secret', 'fallback'));
    }

    public function testLegacyPlainTextSecretFailsClosed(): void
    {
        // A secret row without the 'enc:v1:' prefix is never
        // returned as-is: it fails closed instead of being used
        // as a live credential.
        $this->repository->put(
            'legacy.token',
            'legacy-plain-token',
            true,
            new DateTimeImmutable('2026-01-01 00:00:00', new DateTimeZone('UTC')),
        );

        $this->expectException(SettingsDecryptionException::class);

        $this->service->getSecret('legacy.token');
    }

    public function testGetBoolParsesOneAndTrueAsTrue(): void
    {
        $this->service->setPlain('feature.one', '1');
        $this->service->setPlain('feature.true', 'true');

        self::assertTrue($this->service->getBool('feature.one', false));
        self::assertTrue($this->service->getBool('feature.true', false));
    }

    public function testGetBoolParsesZeroAndFalseAsFalse(): void
    {
        $this->service->setPlain('feature.zero', '0');
        $this->service->setPlain('feature.false', 'false');

        self::assertFalse($this->service->getBool('feature.zero', true));
        self::assertFalse($this->service->getBool('feature.false', true));
    }

    public function testGetBoolFallsBackToTheDefault(): void
    {
        $this->service->setPlain('feature.weird', 'yes');

        self::assertTrue($this->service->getBool('feature.weird', true));
        self::assertFalse($this->service->getBool('feature.weird', false));
        self::assertTrue($this->service->getBool('feature.absent', true));
        self::assertFalse($this->service->getBool('feature.absent', false));
    }

    public function testGetIntParsesIntegers(): void
    {
        $this->service->setPlain('limit.count', '42');
        $this->service->setPlain('offset.count', '-7');

        self::assertSame(42, $this->service->getInt('limit.count', 99));
        self::assertSame(-7, $this->service->getInt('offset.count', 99));
    }

    public function testGetIntFallsBackToTheDefault(): void
    {
        $this->service->setPlain('limit.decimal', '4.2');
        $this->service->setPlain('limit.word', 'many');

        self::assertSame(99, $this->service->getInt('limit.decimal', 99));
        self::assertSame(99, $this->service->getInt('limit.word', 99));
        self::assertSame(99, $this->service->getInt('limit.absent', 99));
        self::assertNull($this->service->getInt('limit.absent', null));
    }

    public function testInvalidKeysThrowOnGet(): void
    {
        foreach (self::invalidKeys() as $invalidKey) {
            self::assertInvalidKeyThrows(
                fn (): mixed => $this->service->getPlain($invalidKey),
                'getPlain accepted an invalid key.',
            );
            self::assertInvalidKeyThrows(
                fn (): mixed => $this->service->getSecret($invalidKey),
                'getSecret accepted an invalid key.',
            );
        }
    }

    public function testInvalidKeysThrowOnSet(): void
    {
        foreach (self::invalidKeys() as $invalidKey) {
            self::assertInvalidKeyThrows(
                function () use ($invalidKey): void {
                    $this->service->setPlain($invalidKey, 'value');
                },
                'setPlain accepted an invalid key.',
            );
            self::assertInvalidKeyThrows(
                function () use ($invalidKey): void {
                    $this->service->setSecret($invalidKey, 'value');
                },
                'setSecret accepted an invalid key.',
            );
        }

        self::assertSame([], $this->service->keys());
    }

    public function testInvalidKeysThrowOnDeleteAndHas(): void
    {
        foreach (self::invalidKeys() as $invalidKey) {
            self::assertInvalidKeyThrows(
                function () use ($invalidKey): void {
                    $this->service->delete($invalidKey);
                },
                'delete accepted an invalid key.',
            );
            self::assertInvalidKeyThrows(
                fn (): mixed => $this->service->has($invalidKey),
                'has accepted an invalid key.',
            );
        }
    }

}
