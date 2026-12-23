<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Armory;

use App\Armory\ArmoryViewerConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ArmoryViewerConfigTest extends TestCase
{
    private string|false $originalBase;

    private string|false $originalEnv;

    protected function setUp(): void
    {
        $this->originalBase = getenv('ARMORY_MODEL_BASE');
        $this->originalEnv = getenv('APP_ENV');
    }

    protected function tearDown(): void
    {
        $this->restore('ARMORY_MODEL_BASE', $this->originalBase);
        $this->restore('APP_ENV', $this->originalEnv);
    }

    public function testAnOriginWithAPathIsKeptAndLowercased(): void
    {
        putenv('ARMORY_MODEL_BASE=https://Example.COM/modelviewer/');

        self::assertSame('https://example.com/modelviewer', ArmoryViewerConfig::base());
    }

    public function testTheOriginDropsThePathAndKeepsThePort(): void
    {
        putenv('ARMORY_MODEL_BASE=https://example.com:8443/modelviewer');

        self::assertSame('https://example.com:8443', ArmoryViewerConfig::origin());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rejectedValues(): iterable
    {
        yield 'csp directive' => ['https://x;upgrade-insecure-requests'];
        yield 'other scheme' => ['ftp://example.com/modelviewer'];
        yield 'userinfo' => ['https://user:pass@example.com'];
        yield 'query' => ['https://example.com/modelviewer?x=1'];
        yield 'fragment' => ['https://example.com/modelviewer#x'];
        yield 'whitespace' => ['https://example.com /modelviewer'];
    }

    #[DataProvider('rejectedValues')]
    public function testInvalidValuesAreIgnored(string $value): void
    {
        putenv('ARMORY_MODEL_BASE=' . $value);
        putenv('APP_ENV=production');

        self::assertSame('', ArmoryViewerConfig::base());
        self::assertSame('', ArmoryViewerConfig::origin());
    }

    public function testLocalFallsBackToTheLoopbackServer(): void
    {
        putenv('ARMORY_MODEL_BASE');
        putenv('APP_ENV=local');

        self::assertSame('http://127.0.0.1:8090', ArmoryViewerConfig::base());
        self::assertSame('http://127.0.0.1:8090', ArmoryViewerConfig::origin());
    }

    public function testProductionWithoutABaseHasNoViewer(): void
    {
        putenv('ARMORY_MODEL_BASE');
        putenv('APP_ENV=production');

        self::assertSame('', ArmoryViewerConfig::base());
        self::assertSame('', ArmoryViewerConfig::origin());
    }

    private function restore(string $name, string|false $value): void
    {
        if ($value === false) {
            putenv($name);
        } else {
            putenv($name . '=' . $value);
        }
    }
}
