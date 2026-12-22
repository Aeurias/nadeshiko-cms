<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Armory;

use App\Armory\Armory;
use App\Armory\ArmoryCharacterRepositoryInterface;
use App\Armory\PdoArmoryCharacterRepository;
use App\Armory\ArmoryDbc;
use App\Database\ConnectionFactory;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * MariaDB proof for the equipped-item read: the inventory join, the
 * item template lookup and the tooltip built from both. Temporary
 * tables shadow the real ones for this connection only.
 */
final class PdoArmoryCharacterRepositoryIntegrationTest extends TestCase
{
    private PDO $characters;

    private PDO $world;

    private ArmoryCharacterRepositoryInterface $queries;

    protected function setUp(): void
    {
        if (getenv('RUN_DB_INTEGRATION') !== '1') {
            self::markTestSkipped('Set RUN_DB_INTEGRATION=1 to run the database integration test.');
        }

        $this->characters = ConnectionFactory::createAcoreCharactersConnection();
        try {
            $this->world = ConnectionFactory::createAcoreWorldConnection();
            $this->world->query('SELECT 1');
        } catch (\Throwable $error) {
            self::markTestSkipped('The world database is not reachable here: ' . $error::class);
        }

        $this->characters->exec('DROP TEMPORARY TABLE IF EXISTS character_inventory');
        $this->characters->exec('DROP TEMPORARY TABLE IF EXISTS item_instance');
        $this->characters->exec('CREATE TEMPORARY TABLE character_inventory (guid INT, bag INT, slot INT, item INT)');
        $this->characters->exec('CREATE TEMPORARY TABLE item_instance (guid INT, itemEntry INT, flags INT, enchantments TEXT, randomPropertyId INT)');

        $this->world->exec('DROP TEMPORARY TABLE IF EXISTS item_template');
        $this->world->exec(
            'CREATE TEMPORARY TABLE item_template (entry INT, name VARCHAR(255), Quality INT, ItemLevel INT, class INT, subclass INT,'
            . ' InventoryType INT, armor INT, dmg_min1 FLOAT, dmg_max1 FLOAT, delay INT,'
            . ' stat_type1 INT, stat_value1 INT, stat_type2 INT, stat_value2 INT, stat_type3 INT, stat_value3 INT,'
            . ' stat_type4 INT, stat_value4 INT, stat_type5 INT, stat_value5 INT, stat_type6 INT, stat_value6 INT,'
            . ' stat_type7 INT, stat_value7 INT, stat_type8 INT, stat_value8 INT, stat_type9 INT, stat_value9 INT,'
            . ' stat_type10 INT, stat_value10 INT, MaxDurability INT, RequiredLevel INT, SellPrice INT, bonding INT, maxcount INT, stackable INT, AllowableClass INT, AllowableRace INT,'
            . ' spellid_1 INT, spelltrigger_1 INT, spellid_2 INT, spelltrigger_2 INT, spellid_3 INT, spelltrigger_3 INT,'
            . ' spellid_4 INT, spelltrigger_4 INT, spellid_5 INT, spelltrigger_5 INT)',
        );

        $armory = new Armory(
            new ArmoryDbc(dirname(__DIR__, 2) . '/resources/armory/dbc'),
            $this->characters,
            $this->world,
            'Test Realm',
            '1',
            null,
            '/assets/armory',
            'https://example.test/icons',
        );
        $this->queries = new PdoArmoryCharacterRepository($armory, $armory->dbc);
    }

    protected function tearDown(): void
    {
        if (!isset($this->characters)) {
            return;
        }

        $this->characters->exec('DROP TEMPORARY TABLE IF EXISTS character_inventory');
        $this->characters->exec('DROP TEMPORARY TABLE IF EXISTS item_instance');
        if (isset($this->world)) {
            $this->world->exec('DROP TEMPORARY TABLE IF EXISTS item_template');
        }
    }

    public function testReadsEquippedItemsAndBuildsTheirTooltips(): void
    {
        $this->characters->exec("INSERT INTO item_instance VALUES (500, 1234, 0, '', 0)");
        $this->characters->exec('INSERT INTO character_inventory VALUES (77, 0, 4, 500)');
        $this->characters->exec('INSERT INTO character_inventory VALUES (77, 1, 0, 500)');
        $this->world->exec(
            "INSERT INTO item_template (entry, name, Quality, ItemLevel, class, subclass, InventoryType, armor, dmg_min1, dmg_max1, delay,"
            . ' stat_type1, stat_value1, MaxDurability, RequiredLevel, SellPrice, bonding, spellid_1, spelltrigger_1)'
            . " VALUES (1234, 'Test Blade', 3, 60, 2, 7, 13, 0, 10, 20, 1500, 3, 12, 75, 1, 12345, 1, 0, 0)",
        );

        $items = $this->queries->equipment(77);

        self::assertCount(1, $items, 'only the equipped (bag 0) row counts');
        $item = $items[0];
        self::assertSame(4, (int) $item['slot']);
        self::assertSame(3, (int) $item['quality']);
        self::assertSame('Test Blade', $item['tooltip']['name']);
        self::assertContains('Sell Price: 1g 23s 45c', array_column($item['tooltip']['lines'], 'text'));
    }

    public function testReturnsNothingForAnUnequippedCharacter(): void
    {
        self::assertSame([], $this->queries->equipment(78));
    }
}
