<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Settings;

use App\Settings\SettingsEncryption;
use App\Settings\SiteSettingsService;
use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;

final class SiteSettingsServiceTest extends SiteSettingsServiceTestCase
{
    public function testAFailedBulkLoadIsRetriedInsteadOfServingEmptyDefaults(): void
    {
        $this->repository->put('site.name', 'Nadeshiko', false, new DateTimeImmutable('2026-01-01 00:00:00 UTC'));
        $this->repository->failNextListAll();

        try {
            $this->service->getPlain('site.name');
            self::fail('The repository failure must propagate to the caller.');
        } catch (\RuntimeException) {
        }

        self::assertSame('Nadeshiko', $this->service->getPlain('site.name'), 'A failed load must not be cached as empty.');
    }

    public function testReadsShareOneBulkLoad(): void
    {
        $this->service->setPlain('site.name', 'Nadeshiko');
        $this->service->setSecret('site.token', 'secret-value');

        self::assertSame('Nadeshiko', $this->service->getPlain('site.name'));
        self::assertSame('secret-value', $this->service->getSecret('site.token'));
        self::assertTrue($this->service->has('site.name'));
        self::assertSame(['site.name', 'site.token'], $this->service->keys());
        self::assertSame(1, $this->repository->listAllCalls);

        // Writes through the service keep the loaded map coherent.
        $this->service->setPlain('site.name', 'Changed');
        self::assertSame('Changed', $this->service->getPlain('site.name'));
        self::assertSame(1, $this->repository->listAllCalls);
    }

    public function testPlainValueRoundTripsAsIs(): void
    {
        $this->service->setPlain('site.name', 'Nadeshiko');

        self::assertSame('Nadeshiko', $this->service->getPlain('site.name'));
        self::assertSame('Nadeshiko', $this->service->getPlain('site.name', 'fallback'));
        self::assertTrue($this->service->has('site.name'));

        $record = $this->repository->get('site.name');
        self::assertNotNull($record);
        self::assertFalse($record->isSecret);
        self::assertSame('Nadeshiko', $record->valueText);
    }

    public function testAbsentPlainKeyReturnsTheDefault(): void
    {
        self::assertNull($this->service->getPlain('missing.key'));
        self::assertSame('fallback', $this->service->getPlain('missing.key', 'fallback'));
        self::assertFalse($this->service->has('missing.key'));
    }

    public function testSetManySavesOnceAndKeepsTheCacheCoherent(): void
    {
        $this->service->setPlain('site.name', 'Nadeshiko');
        self::assertSame(1, $this->repository->putCalls);

        $this->service->setMany([
            'site.name' => ['value' => 'Changed', 'isSecret' => false],
            'smtp.password' => ['value' => 's3cret-value', 'isSecret' => true],
        ]);

        self::assertSame(1, $this->repository->saveAllCalls);
        self::assertSame(1, $this->repository->putCalls);
        self::assertSame('Changed', $this->service->getPlain('site.name'));
        self::assertSame('s3cret-value', $this->service->getSecret('smtp.password'));
        self::assertSame(1, $this->repository->listAllCalls);
        self::assertSame('Changed', $this->repository->get('site.name')?->valueText);
        self::assertTrue($this->repository->get('smtp.password')?->isSecret);
    }

    public function testSetManyValidatesEveryKeyBeforeWriting(): void
    {
        try {
            $this->service->setMany([
                'valid.key' => ['value' => 'value', 'isSecret' => false],
                'Invalid key' => ['value' => 'value', 'isSecret' => false],
            ]);
            self::fail('An invalid key must be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Invalid setting key.', $exception->getMessage());
        }

        self::assertSame(0, $this->repository->saveAllCalls);
        self::assertSame(0, $this->repository->putCalls);
    }

    public function testSetManyFailureLeavesStoredAndCachedValuesUnchanged(): void
    {
        $this->service->setPlain('site.name', 'Original');
        self::assertSame('Original', $this->service->getPlain('site.name'));
        $this->repository->failNextSaveAll = true;

        try {
            $this->service->setMany([
                'site.name' => ['value' => 'Changed', 'isSecret' => false],
                'new.key' => ['value' => 'New', 'isSecret' => false],
            ]);
            self::fail('A failed bulk save must throw.');
        } catch (RuntimeException $exception) {
            self::assertSame('Bulk save failed.', $exception->getMessage());
        }

        self::assertSame('Original', $this->service->getPlain('site.name'));
        self::assertFalse($this->service->has('new.key'));
        self::assertSame('Original', $this->repository->get('site.name')?->valueText);
        self::assertNull($this->repository->get('new.key'));
        self::assertSame(1, $this->repository->listAllCalls);
    }

    public function testSetManyFallsBackToPerKeyWritesWithoutBulkSupport(): void
    {
        $repository = new PerKeySiteSettingsRepository();
        $service = new SiteSettingsService(
            $repository,
            new SettingsEncryption(static fn (): string => 'service-test-key-0123456789abcdef'),
        );

        $service->setMany([
            'site.name' => ['value' => 'Nadeshiko', 'isSecret' => false],
            'smtp.password' => ['value' => 's3cret-value', 'isSecret' => true],
        ]);

        self::assertSame(2, $repository->putCalls);
        self::assertSame('Nadeshiko', $service->getPlain('site.name'));
        self::assertSame('s3cret-value', $service->getSecret('smtp.password'));
    }

    public function testSetManyWithNoEntriesWritesNothing(): void
    {
        $this->service->setMany([]);

        self::assertSame(0, $this->repository->saveAllCalls);
        self::assertSame(0, $this->repository->putCalls);
    }

    public function testDeleteRemovesASetting(): void
    {
        $this->service->setPlain('site.name', 'Nadeshiko');
        $this->service->setSecret('smtp.password', 's3cret-value');

        $this->service->delete('smtp.password');

        self::assertFalse($this->service->has('smtp.password'));
        self::assertNull($this->service->getSecret('smtp.password'));
        self::assertNull($this->repository->get('smtp.password'));
        self::assertSame('Nadeshiko', $this->service->getPlain('site.name'));
    }

    public function testKeysListsEveryStoredKeyInOrder(): void
    {
        $this->service->setPlain('zeta.key', 'z');
        $this->service->setPlain('alpha.key', 'a');
        $this->service->setSecret('middle.secret', 'm');

        self::assertSame(
            ['alpha.key', 'middle.secret', 'zeta.key'],
            $this->service->keys(),
        );

        $this->service->delete('middle.secret');

        self::assertSame(['alpha.key', 'zeta.key'], $this->service->keys());
    }

}
