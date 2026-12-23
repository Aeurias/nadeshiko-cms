<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Armory;

use App\Armory\ArmoryDbc;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ArmoryDbcTest extends TestCase
{
    private string $directory;

    private string $cacheDirectory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/armory-dbc-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
        $this->cacheDirectory = sys_get_temp_dir() . '/armory-dbc-cache-' . bin2hex(random_bytes(4));
        mkdir($this->cacheDirectory, 0700);
        file_put_contents(
            $this->directory . '/Sample_3.3.5_12340.csv',
            "ID,TabID,Name_lang[0],Value\n1,41,Alpha,10\n2,42,Beta,20\n3,41,Gamma,0\n",
        );
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->directory);
        $this->removeDirectory($this->cacheDirectory);
    }

    public function testRowsCamelCasesHeadersAndCastsNumericCells(): void
    {
        $row = (new ArmoryDbc($this->directory))->rows('Sample_3.3.5_12340.csv')[0];

        self::assertSame(['id' => 1, 'tabId' => 41, 'nameLang0' => 'Alpha', 'value' => 10], $row);
    }

    public function testRowsKeepsOnlyTheWhitelistedFields(): void
    {
        $rows = (new ArmoryDbc($this->directory))->rows('Sample_3.3.5_12340.csv', ['id', 'nameLang0']);

        self::assertSame([['id' => 1, 'nameLang0' => 'Alpha'], ['id' => 2, 'nameLang0' => 'Beta'], ['id' => 3, 'nameLang0' => 'Gamma']], $rows);
    }

    public function testRowsCachesPerFieldSelection(): void
    {
        $dbc = new ArmoryDbc($this->directory);

        self::assertSame(
            $dbc->rows('Sample_3.3.5_12340.csv', ['id']),
            $dbc->rows('Sample_3.3.5_12340.csv', ['id']),
        );
    }

    public function testFindAllStreamsOnlyMatchingRows(): void
    {
        $rows = (new ArmoryDbc($this->directory))->findAll(
            'Sample_3.3.5_12340.csv',
            ['id', 'value'],
            static fn (array $row): bool => $row['value'] > 0,
        );

        self::assertSame([['id' => 1, 'value' => 10], ['id' => 2, 'value' => 20]], $rows);
    }

    public function testMissingFileThrows(): void
    {
        $this->expectException(RuntimeException::class);

        (new ArmoryDbc($this->directory))->rows('Nope.csv');
    }

    public function testIndexByIdKeysRowsByTheIdColumn(): void
    {
        $index = $this->dbc()->indexById('Sample_3.3.5_12340.csv', ['id', 'nameLang0']);

        self::assertSame([
            1 => ['id' => 1, 'nameLang0' => 'Alpha'],
            2 => ['id' => 2, 'nameLang0' => 'Beta'],
            3 => ['id' => 3, 'nameLang0' => 'Gamma'],
        ], $index);
    }

    public function testIndexByIdIgnoresACorruptCacheFileAndRebuildsIt(): void
    {
        $expected = $this->dbc()->indexById('Sample_3.3.5_12340.csv', ['id', 'nameLang0']);
        $cacheFiles = $this->cacheFiles();
        self::assertCount(1, $cacheFiles);
        file_put_contents($cacheFiles[0], 'corrupt');

        $rebuilt = $this->dbc()->indexById('Sample_3.3.5_12340.csv', ['id', 'nameLang0']);

        self::assertSame($expected, $rebuilt);
        $contents = file_get_contents($cacheFiles[0]);
        self::assertIsString($contents);
        self::assertSame($expected, unserialize($contents, ['allowed_classes' => false]));
    }

    public function testIndexByIdThrowsWhenAColumnIsMissing(): void
    {
        file_put_contents($this->directory . '/NoId.csv', "Name,Value\nAlpha,10\n");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Armory data file NoId.csv is missing the id column.');

        $this->dbc()->indexById('NoId.csv', ['name']);
    }

    public function testIndexByIdReadsAFileWithABomInTheHeader(): void
    {
        file_put_contents($this->directory . '/Bom.csv', "\u{FEFF}ID,Name\n1,Alpha\n");

        $index = $this->dbc()->indexById('Bom.csv', ['id', 'name']);

        self::assertSame([1 => ['id' => 1, 'name' => 'Alpha']], $index);
    }

    public function testIndexByIdReplacesAStaleCacheFileAfterTheCsvChanges(): void
    {
        self::assertSame('Alpha', $this->dbc()->indexById('Sample_3.3.5_12340.csv', ['id', 'nameLang0'])[1]['nameLang0']);

        $csvPath = $this->directory . '/Sample_3.3.5_12340.csv';
        file_put_contents($csvPath, "ID,TabID,Name_lang[0],Value\n1,41,Omega,10\n2,42,Beta,20\n3,41,Gamma,0\n");
        touch($csvPath, time() + 10);

        self::assertSame('Omega', $this->dbc()->indexById('Sample_3.3.5_12340.csv', ['id', 'nameLang0'])[1]['nameLang0']);
    }

    public function testIndexByIdFallsBackWhenTheCacheDirectoryIsNotPrivate(): void
    {
        chmod($this->cacheDirectory, 0755);

        $index = $this->dbc()->indexById('Sample_3.3.5_12340.csv', ['id', 'nameLang0']);

        self::assertSame('Alpha', $index[1]['nameLang0']);
        self::assertSame([], $this->cacheFiles());
    }

    public function testRowsPadsShortRowsWithEmptyCells(): void
    {
        file_put_contents($this->directory . '/Ragged.csv', "ID,Name,Value\n1,Alpha\n2,Beta,20,extra\n");

        self::assertSame([
            ['id' => 1, 'name' => 'Alpha', 'value' => ''],
            ['id' => 2, 'name' => 'Beta', 'value' => 20],
        ], $this->dbc()->rows('Ragged.csv'));
    }

    public function testHeaderOnlyFileHasNoRows(): void
    {
        file_put_contents($this->directory . '/Empty.csv', "ID,Name\n");

        self::assertSame([], $this->dbc()->rows('Empty.csv'));
        self::assertSame([], $this->dbc()->indexById('Empty.csv', ['id', 'name']));
    }

    private function dbc(): ArmoryDbc
    {
        return new ArmoryDbc($this->directory, $this->cacheDirectory);
    }

    /**
     * @return list<string>
     */
    private function cacheFiles(): array
    {
        $files = glob($this->cacheDirectory . '/*.ser');

        return $files === false ? [] : $files;
    }

    private function removeDirectory(string $directory): void
    {
        $entries = glob($directory . '/*');
        foreach ($entries === false ? [] : $entries as $entry) {
            unlink($entry);
        }
        if (is_dir($directory)) {
            rmdir($directory);
        }
    }
}
