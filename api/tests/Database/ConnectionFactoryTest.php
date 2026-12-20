<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Database;

use App\Database\ConnectionFactory;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Blank primary env values (as copied from .env.example) must not shadow
 * populated fallback names. Gated like the other database tests.
 */
final class ConnectionFactoryTest extends TestCase
{
    /**
     * @var array<string, string|false>
     */
    private array $savedEnv = [];

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
            unset($_ENV[$name], $_SERVER[$name]);
        }
        $this->savedEnv = [];
    }

    public function testBlankPrimaryNamesFallBackToLegacyNames(): void
    {
        if (getenv('RUN_DB_INTEGRATION') !== '1') {
            self::markTestSkipped('Set RUN_DB_INTEGRATION=1 to run database tests.');
        }

        $this->setEnv('DB_CMS_HOST', '');
        $this->setEnv('DB_CMS_USER', '');
        $this->setEnv('DB_CMS_PASS', '');
        $indexedHost = getenv('DB_INDEXES_HOST');
        $this->setEnv('DB_INDEXES_HOST', $indexedHost === false || $indexedHost === '' ? 'db' : $indexedHost);
        $this->setEnv('DB_INDEXES_PORT', '3306');
        $this->setEnv('DB_INDEXES_USER', 'wow_cms_dev');
        $this->setEnv('DB_INDEXES_PASSWORD', 'dev-only-change-me');
        $this->setEnv('DB_CMS_NAME', 'wow_cms');

        $pdo = ConnectionFactory::createCmsConnection();

        $statement = $pdo->query('SELECT 1');
        self::assertNotFalse($statement);
        self::assertSame(1, (int) $statement->fetchColumn());
    }

    public function testAcoreCharactersConnectionFallsBackToLegacyNames(): void
    {
        if (getenv('RUN_DB_INTEGRATION') !== '1') {
            self::markTestSkipped('Set RUN_DB_INTEGRATION=1 to run database tests.');
        }

        $this->setEnv('DB_ACORE_CHARACTERS_HOST', '');
        $this->setEnv('DB_ACORE_CHARACTERS_PORT', '');
        $this->setEnv('DB_ACORE_CHARACTERS_NAME', 'acore_characters_test');
        $this->setEnv('DB_ACORE_CHARACTERS_USER', '');
        $this->setEnv('DB_ACORE_CHARACTERS_PASS', '');
        $this->setEnv('DB_ACORE_CHARACTERS_PASSWORD', '');
        $this->setEnv('DB_CMS_HOST', '');
        $this->setEnv('DB_CMS_PORT', '');
        $this->setEnv('DB_CMS_USER', '');
        $this->setEnv('DB_CMS_PASS', '');
        $this->setEnv('DB_CMS_PASSWORD', '');
        $indexedHost = getenv('DB_INDEXES_HOST');
        $this->setEnv('DB_INDEXES_HOST', $indexedHost === false || $indexedHost === '' ? 'db' : $indexedHost);
        $this->setEnv('DB_INDEXES_PORT', '3306');
        $this->setEnv('DB_INDEXES_USER', 'wow_cms_dev');
        $this->setEnv('DB_INDEXES_PASSWORD', 'dev-only-change-me');

        $pdo = ConnectionFactory::createAcoreCharactersConnection();

        $statement = $pdo->query('SELECT DATABASE()');
        self::assertNotFalse($statement);
        self::assertSame('acore_characters_test', $statement->fetchColumn());
    }

    public function testInvalidPortsAreRejectedBeforeConnecting(): void
    {
        $this->setEnv('DB_CMS_HOST', 'db.invalid');
        $this->setEnv('DB_CMS_NAME', 'wow_cms');
        $this->setEnv('DB_CMS_USER', 'someone');

        foreach (['99999', 'not-a-port', '0', '-1', '3306;evil'] as $port) {
            $this->setEnv('DB_CMS_PORT', $port);

            try {
                ConnectionFactory::createCmsConnection();
                self::fail('Port must be rejected: ' . $port);
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('CMS database', $exception->getMessage());
                self::assertStringNotContainsString($port, $exception->getMessage());
            }
        }
    }

    private function setEnv(string $name, string $value): void
    {
        if (!array_key_exists($name, $this->savedEnv)) {
            $this->savedEnv[$name] = getenv($name);
        }
        putenv($name . '=' . $value);
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }
}
