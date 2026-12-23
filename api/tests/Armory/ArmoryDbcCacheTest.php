<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Armory;

use App\Armory\ArmoryDbcCache;
use PHPUnit\Framework\TestCase;

final class ArmoryDbcCacheTest extends TestCase
{
    private string $directory;

    private string $csvPath;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/armory-cache-' . bin2hex(random_bytes(4));
        mkdir($this->directory, 0700);
        $this->csvPath = $this->directory . '/Sample.csv';
        file_put_contents($this->csvPath, "ID,Name\n1,Alpha\n");
    }

    protected function tearDown(): void
    {
        $entries = glob($this->directory . '/*');
        foreach ($entries === false ? [] : $entries as $entry) {
            unlink($entry);
        }
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }

    public function testWritePrunesExpiredEntriesAndTemporaryFiles(): void
    {
        $cache = new ArmoryDbcCache($this->directory);
        $expired = $this->seedEntry('expired', time() - 700000);
        $temporary = $this->directory . '/orphan.ser.tmp-99-deadbeef';
        file_put_contents($temporary, 'partial');
        touch($temporary, time() - 700000);

        $fresh = $cache->path($this->csvPath, 'fresh');
        self::assertNotNull($fresh);
        $cache->write($fresh, [1 => ['id' => 1]]);

        self::assertFileDoesNotExist($expired);
        self::assertFileDoesNotExist($temporary);
        self::assertFileExists($fresh);
    }

    public function testWriteWithoutPruningKeepsExpiredEntriesUntilTheNextPrune(): void
    {
        $cache = new ArmoryDbcCache($this->directory);
        $expired = $this->seedEntry('expired', time() - 700000);

        $first = $cache->path($this->csvPath, 'first');
        self::assertNotNull($first);
        $cache->write($first, [1 => ['id' => 1]], false);
        self::assertFileExists($expired);

        $second = $cache->path($this->csvPath, 'second');
        self::assertNotNull($second);
        $cache->write($second, [2 => ['id' => 2]]);
        self::assertFileDoesNotExist($expired);
    }

    public function testWriteEvictsTheOldestEntriesBeyondTheCap(): void
    {
        $cache = new ArmoryDbcCache($this->directory, 3);
        $oldest = $this->seedEntry('oldest', time() - 300);
        $middle = $this->seedEntry('middle', time() - 200);
        $newest = $this->seedEntry('newest', time() - 100);

        $fresh = $cache->path($this->csvPath, 'fresh');
        self::assertNotNull($fresh);
        $cache->write($fresh, [1 => ['id' => 1]]);

        self::assertFileDoesNotExist($oldest);
        self::assertFileExists($middle);
        self::assertFileExists($newest);
        self::assertFileExists($fresh);
        self::assertCount(3, $this->entryFiles());
    }

    public function testReadRefreshesTheModificationTime(): void
    {
        $cache = new ArmoryDbcCache($this->directory);
        $path = $cache->path($this->csvPath, 'row');
        self::assertNotNull($path);
        $cache->write($path, [1 => ['id' => 1, 'name' => 'Alpha']], false);
        touch($path, time() - 100000);

        self::assertSame([1 => ['id' => 1, 'name' => 'Alpha']], $cache->read($path));
        self::assertFileIsRecent($path);
    }

    private function seedEntry(string $name, int $modifiedAt): string
    {
        $path = $this->directory . '/' . $name . '.ser';
        file_put_contents($path, serialize([]));
        touch($path, $modifiedAt);

        return $path;
    }

    /**
     * @return list<string>
     */
    private function entryFiles(): array
    {
        $files = glob($this->directory . '/*.ser');

        return $files === false ? [] : $files;
    }

    private static function assertFileIsRecent(string $path): void
    {
        $mtime = filemtime($path);
        self::assertNotFalse($mtime);
        self::assertGreaterThanOrEqual(time() - 5, $mtime);
    }
}
