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

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/armory-dbc-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
        file_put_contents(
            $this->directory . '/Sample_3.3.5_12340.csv',
            "ID,TabID,Name_lang[0],Value\n1,41,Alpha,10\n2,42,Beta,20\n3,41,Gamma,0\n",
        );
    }

    protected function tearDown(): void
    {
        $files = glob($this->directory . '/*');
        array_map('unlink', $files === false ? [] : $files);
        rmdir($this->directory);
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

    public function testFindReturnsTheFirstMatchingRowOrNull(): void
    {
        $dbc = new ArmoryDbc($this->directory);

        self::assertSame('Beta', $dbc->find('Sample_3.3.5_12340.csv', static fn (array $row): bool => $row['tabId'] === 42)['nameLang0'] ?? null);
        self::assertNull($dbc->find('Sample_3.3.5_12340.csv', static fn (array $row): bool => $row['tabId'] === 99));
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
}
