<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Armory;

use PDO;

/**
 * Armory character-page SQL against the AzerothCore databases,
 * mirroring upstream armory queries. Read-only. If a query here
 * needs a column you are not sure exists, check the dump first -
 * guessing column names is how armory pages 500 in production.
 */
final class PdoArmoryCharacterRepository implements ArmoryCharacterRepositoryInterface
{
    public function __construct(
        private readonly Armory $armory,
        private readonly ArmoryDbc $dbc,
    ) {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string|int $character): ?array
    {
        $where = is_string($character) ? 'LOWER(`characters`.`name`) = LOWER(?)' : '`characters`.`guid` = ?';
        $staffAccounts = $this->armory->hideGameMasters ? $this->staffAccountIds() : [];
        $staffFilter = '';
        if ($this->armory->hideGameMasters && $staffAccounts !== []) {
            $staffFilter = ' AND `characters`.`account` NOT IN ('
                . implode(',', array_map('intval', $staffAccounts)) . ')';
        }

        $statement = $this->armory->characters->prepare(
            'SELECT `characters`.`guid`, `characters`.`name`, `characters`.`account`, `race`, `class`, `gender`, `level`,'
            . ' `skin`, `face`, `hairStyle`, `hairColor`, `facialStyle`, `playerFlags`, `online`, `totaltime`, `guild`.`name` AS `guild`, `guild_member`.`guildid` AS `guildId`'
            . ' FROM `characters`'
            . ' LEFT JOIN `guild_member` ON `guild_member`.`guid` = `characters`.`guid`'
            . ' LEFT JOIN `guild` ON `guild`.`guildid` = `guild_member`.`guildid`'
            . ' WHERE ' . $where . ' AND `deleteInfos_Account` IS NULL' . $staffFilter . ' LIMIT 1',
        );
        $statement->execute([$character]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * Ids of accounts with any game master access on this realm, read
     * from the auth database handle rather than joining across it.
     *
     * @return list<int>
     */
    private function staffAccountIds(): array
    {
        if ($this->armory->auth === null) {
            return [];
        }

        $statement = $this->armory->auth->prepare(
            'SELECT DISTINCT `id` FROM `account_access` WHERE `gmlevel` > 0 AND `RealmID` IN (-1, ?)',
        );
        $statement->execute([(int) $this->armory->realmId]);

        return array_values(array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function equipment(int $guid): array
    {
        $statement = $this->armory->characters->prepare(
            'SELECT character_inventory.slot, item_instance.itemEntry, item_instance.flags,'
            . ' item_instance.enchantments, item_instance.randomPropertyId'
            . ' FROM character_inventory'
            . ' JOIN item_instance ON item_instance.guid = character_inventory.item'
            . ' WHERE character_inventory.guid = ? AND character_inventory.bag = 0'
            . ' AND character_inventory.slot IN (0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18)',
        );
        $statement->execute([$guid]);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        if ($rows === []) {
            return [];
        }

        $entries = array_column($rows, 'itemEntry');
        $placeholders = implode(',', array_fill(0, count($entries), '?'));
        $template = $this->armory->world()->prepare(
            'SELECT entry, name, Quality, ItemLevel, class, subclass, InventoryType, armor, dmg_min1, dmg_max1, delay,'
            . ' stat_type1, stat_value1, stat_type2, stat_value2, stat_type3, stat_value3, stat_type4, stat_value4,'
            . ' stat_type5, stat_value5, stat_type6, stat_value6, stat_type7, stat_value7, stat_type8, stat_value8,'
            . ' stat_type9, stat_value9, stat_type10, stat_value10, MaxDurability, RequiredLevel, SellPrice, bonding, maxcount, stackable, AllowableClass, AllowableRace,'
            . ' spellid_1, spelltrigger_1, spellid_2, spelltrigger_2, spellid_3, spelltrigger_3, spellid_4, spelltrigger_4, spellid_5, spelltrigger_5'
            . ' FROM item_template WHERE entry IN (' . $placeholders . ')',
        );
        $template->execute($entries);
        $templates = [];
        foreach ($template->fetchAll(PDO::FETCH_ASSOC) as $item) {
            $templates[$item['entry']] = $item;
        }

        $spellIds = [];
        foreach ($templates as $templateRow) {
            for ($i = 1; $i <= 5; ++$i) {
                $spellId = (int) ($templateRow['spellid_' . $i] ?? 0);
                if ($spellId > 0) {
                    $spellIds[$spellId] = true;
                }
            }
        }
        $spells = [];
        if ($spellIds !== []) {
            $spells = $this->dbc->rowsById('Spell_armory.csv', Armory::SPELL_FIELDS, array_keys($spellIds));

            // Descriptions can reference another spell's effect
            // ($60302s1); load those spells too so the tooltip can
            // substitute their values.
            $referenced = [];
            foreach ($spells as $spellRow) {
                if (preg_match_all('/\$(\d+)[sm]\d/', (string) $spellRow['descriptionLang0'], $matches) > 0) {
                    foreach ($matches[1] as $referencedId) {
                        $id = (int) $referencedId;
                        if (!isset($spells[$id])) {
                            $referenced[$id] = true;
                        }
                    }
                }
            }
            if ($referenced !== []) {
                $spells += $this->dbc->rowsById('Spell_armory.csv', Armory::SPELL_FIELDS, array_keys($referenced));
            }
        }

        $entryIds = [];
        foreach ($rows as $row) {
            $entryIds[(int) $row['itemEntry']] = true;
        }
        $byId = $this->dbc->rowsById(
            'Item_3.3.5_12340.csv',
            ['id', 'classId', 'subclassId', 'displayInfoId'],
            array_keys($entryIds),
        );

        foreach ($rows as &$equipped) {
            $item = $byId[$equipped['itemEntry']] ?? [];
            $equipped['classId'] = $item['classId'] ?? 0;
            $equipped['subclassId'] = $item['subclassId'] ?? 0;
            $equipped['displayInfoId'] = $item['displayInfoId'] ?? 0;
            $equipped['quality'] = $templates[$equipped['itemEntry']]['Quality'] ?? 1;
            $equipped['tooltip'] = isset($templates[$equipped['itemEntry']]) ? ArmoryItemTooltip::build($templates[$equipped['itemEntry']], $spells) : null;
        }
        unset($equipped);

        return array_values($rows);
    }

    /**
     * @return list<array{talentGroup: int, glyphs: list<array{id: int, slot: int}>}>
     */
    public function glyphs(int $guid): array
    {
        $statement = $this->armory->characters->prepare(
            'SELECT talentGroup, glyph1, glyph2, glyph3, glyph4, glyph5, glyph6 FROM character_glyphs WHERE guid = ?',
        );
        $statement->execute([$guid]);
        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $glyphs = [];
            foreach (array_slice(array_values($row), 1) as $slot => $glyphId) {
                $glyphId = (int) $glyphId;
                if ($glyphId !== 0) {
                    $glyphs[] = ['id' => $glyphId, 'slot' => $slot];
                }
            }
            $rows[] = [
                'talentGroup' => (int) $row['talentGroup'],
                'glyphs' => $glyphs,
            ];
        }

        return $rows;
    }

    /**
     * @return array{0: list<int>, 1: list<int>}
     */
    public function talents(int $guid): array
    {
        $statement = $this->armory->characters->prepare('SELECT spell, specMask FROM character_talent WHERE guid = ?');
        $statement->execute([$guid]);
        $talents = [[], []];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $mask = (int) $row['specMask'];
            if ($mask === 1 || $mask === 3) {
                $talents[0][] = (int) $row['spell'];
            }
            if ($mask === 2 || $mask === 3) {
                $talents[1][] = (int) $row['spell'];
            }
        }

        return $talents;
    }

    /**
     * @return array<string, int>
     */
    public function earnedAchievements(int $guid): array
    {
        $statement = $this->armory->characters->prepare('SELECT achievement, date FROM character_achievement WHERE guid = ?');
        $statement->execute([$guid]);
        $earned = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $earned[(string) $row['achievement']] = (int) $row['date'];
        }

        return $earned;
    }

    /**
     * Computed character stats as the worldserver last saved them.
     *
     * @return array<string, mixed>|null
     */
    public function characterStats(int $guid): ?array
    {
        try {
            $statement = $this->armory->characters->prepare(
                'SELECT maxhealth, strength, agility, stamina, intellect, spirit, armor,'
                . ' resHoly, resFire, resNature, resFrost, resShadow, resArcane,'
                . ' blockPct, dodgePct, parryPct, critPct, rangedCritPct, spellCritPct,'
                . ' attackPower, rangedAttackPower, spellPower, resilience'
                . ' FROM character_stats WHERE guid = ?',
            );
            $statement->execute([$guid]);
            $fetched = $statement->fetch(PDO::FETCH_ASSOC);

            return $fetched === false ? null : $fetched;
        } catch (\PDOException $error) {
            // character_stats is an optional table: only "table doesn't
            // exist" (MySQL 1146, SQLSTATE 42S02) degrades to no data.
            if ((int) ($error->errorInfo[1] ?? 0) !== 1146) {
                throw $error;
            }

            return null;
        }
    }
}
