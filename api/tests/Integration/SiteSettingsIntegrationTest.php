<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Database\ConnectionFactory;
use App\Settings\PdoSiteSettingsRepository;
use App\Settings\SettingsEncryption;
use App\Settings\SiteSettingsService;
use PDO;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Live proof for the site settings storage layer in wow_cms.
 *
 * Skipped unless RUN_DB_INTEGRATION=1. Connects through
 * ConnectionFactory to the local wow_cms database, applies
 * database/011_site_settings.sql twice (the second run proves
 * the IF NOT EXISTS guard), then writes, re-reads, rotates
 * and deletes its own settings rows only. Both keys carry a
 * random suffix and every key is removed again in the
 * finally block.
 */
final class SiteSettingsIntegrationTest extends TestCase
{
    public function testPlainAndSecretSettingsRoundTripThroughPdo(): void
    {
        if (getenv('RUN_DB_INTEGRATION') !== '1') {
            self::markTestSkipped('Set RUN_DB_INTEGRATION=1 to run the database integration test.');
        }

        $this->applyLocalTestDatabaseDefaults();

        $cmsPdo = ConnectionFactory::createCmsConnection();
        $this->applySiteSettingsSchema($cmsPdo);

        $suffix = bin2hex(random_bytes(4));
        $plainKey = 'integration.settings.plain_' . $suffix;
        $secretKey = 'integration.settings.secret_' . $suffix;

        try {
            $this->cleanup($cmsPdo, [$plainKey, $secretKey]);

            $service = $this->serviceFor($cmsPdo);
            $service->setPlain($plainKey, 'integration plain value');
            $service->setSecret($secretKey, 'integration-secret-value');

            // A fresh repository and service instance must read
            // both values back from the stored rows alone.
            $freshRepository = new PdoSiteSettingsRepository($cmsPdo);
            $freshService = new SiteSettingsService(
                $freshRepository,
                new SettingsEncryption(static fn (): string => 'integration-settings-key-0123456789abcdef'),
            );

            self::assertSame('integration plain value', $freshService->getPlain($plainKey));
            self::assertSame('integration-secret-value', $freshService->getSecret($secretKey));
            self::assertTrue($freshService->has($plainKey));
            self::assertTrue($freshService->has($secretKey));
            self::assertContains($plainKey, $freshService->keys());
            self::assertContains($secretKey, $freshService->keys());

            $secretRecord = $freshRepository->get($secretKey);
            self::assertNotNull($secretRecord);
            self::assertTrue($secretRecord->isSecret);
            self::assertStringStartsWith('enc:v1:', $secretRecord->valueText);
            self::assertStringNotContainsString('integration-secret-value', $secretRecord->valueText);

            // Re-saving the same secret rotates the ciphertext
            // (fresh IV) while the readable value stays the same.
            $beforeRotation = $secretRecord->valueText;
            $freshService->setSecret($secretKey, 'integration-secret-value');
            $rotatedRecord = $freshRepository->get($secretKey);
            self::assertNotNull($rotatedRecord);
            self::assertNotSame($beforeRotation, $rotatedRecord->valueText);
            self::assertSame('integration-secret-value', $freshService->getSecret($secretKey));

            // Saving a new secret replaces the readable value.
            $freshService->setSecret($secretKey, 'integration-secret-value-2');
            self::assertSame('integration-secret-value-2', $freshService->getSecret($secretKey));

            $freshService->delete($secretKey);
            self::assertFalse($freshService->has($secretKey));
            self::assertNull($freshService->getSecret($secretKey));
            self::assertNull($freshRepository->get($secretKey));
            self::assertSame('integration plain value', $freshService->getPlain($plainKey));
        } finally {
            $this->cleanup($cmsPdo, [$plainKey, $secretKey]);
        }
    }

    /**
     * Fill unset DB_CMS_* variables with the local test stack values,
     * mirroring BotExclusionsIntegrationTest. Host and credentials
     * only fill variables that are unset or empty, so explicit CI
     * values still win. The database name is pinned to wow_cms.
     */
    private function applyLocalTestDatabaseDefaults(): void
    {
        $defaults = [
            'DB_CMS_HOST' => 'db',
            'DB_CMS_PORT' => '3306',
            'DB_CMS_USER' => 'wow_cms_dev',
            'DB_CMS_PASS' => 'dev-only-change-me',
        ];

        foreach ($defaults as $name => $value) {
            $current = getenv($name);
            if ($current === false || $current === '') {
                putenv($name . '=' . $value);
                $_ENV[$name] = $value;
                $_SERVER[$name] = $value;
            }
        }

        putenv('DB_CMS_NAME=wow_cms');
        $_ENV['DB_CMS_NAME'] = 'wow_cms';
        $_SERVER['DB_CMS_NAME'] = 'wow_cms';
    }

    private function applySiteSettingsSchema(PDO $cmsPdo): void
    {
        $schemaPath = dirname(__DIR__, 2) . '/database/011_site_settings.sql';
        $schema = file_get_contents($schemaPath);
        if ($schema === false) {
            self::fail('Could not read the site settings schema at ' . $schemaPath . '.');
        }

        // 011 runs twice on purpose: the second run must be a
        // no-op, proving its IF NOT EXISTS guard is idempotent.
        foreach ([1, 2] as $attempt) {
            $executed = $cmsPdo->exec($schema);
            self::assertNotFalse($executed, 'Applying database/011_site_settings.sql failed.');
        }
    }

    private function serviceFor(PDO $cmsPdo): SiteSettingsService
    {
        return new SiteSettingsService(
            new PdoSiteSettingsRepository($cmsPdo),
            new SettingsEncryption(static fn (): string => 'integration-settings-key-0123456789abcdef'),
        );
    }

    /**
     * @param list<string> $keys
     */
    private function cleanup(PDO $cmsPdo, array $keys): void
    {
        $repository = new PdoSiteSettingsRepository($cmsPdo);

        foreach ($keys as $key) {
            try {
                $repository->delete($key);
            } catch (Throwable) {
                // A failed cleanup must not mask the real test result.
            }
        }
    }
}
