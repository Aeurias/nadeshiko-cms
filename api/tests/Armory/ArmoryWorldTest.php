<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Armory;

use App\Armory\Armory;
use App\Armory\ArmoryDbc;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ArmoryWorldTest extends TestCase
{
    public function testTheWorldFactoryRunsOnlyOnFirstUseAndOnlyOnce(): void
    {
        $calls = new \stdClass();
        $calls->count = 0;
        $armory = $this->armory(static function () use ($calls): PDO {
            ++$calls->count;

            return new PDO('sqlite::memory:');
        });

        self::assertSame(0, $calls->count);

        $first = $armory->world();
        $second = $armory->world();

        self::assertSame(1, $calls->count);
        self::assertSame($first, $second);
    }

    public function testALiveWorldHandleIsReturnedAsIs(): void
    {
        $handle = new PDO('sqlite::memory:');
        $armory = new Armory(new ArmoryDbc(sys_get_temp_dir()), $handle, $handle, 'Realm', '1', null, '/assets', '/icons');

        self::assertSame($handle, $armory->world());
    }

    public function testWorldThrowsWhenNoHandleOrFactoryIsConfigured(): void
    {
        $armory = new Armory(new ArmoryDbc(sys_get_temp_dir()), new PDO('sqlite::memory:'), null, 'Realm', '1', null, '/assets', '/icons');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('The armory world database is not configured.');

        $armory->world();
    }

    /**
     * @param \Closure(): PDO $factory
     */
    private function armory(\Closure $factory): Armory
    {
        return new Armory(new ArmoryDbc(sys_get_temp_dir()), new PDO('sqlite::memory:'), $factory, 'Realm', '1', null, '/assets', '/icons');
    }
}
