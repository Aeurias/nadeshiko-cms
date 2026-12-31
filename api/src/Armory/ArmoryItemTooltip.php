<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Armory;

/**
 * WoW tooltip lines from one item_template row. Yes, the client
 * format is a pile of special cases wearing a trench coat. Every
 * branch here exists because some item broke the obvious version.
 */
final class ArmoryItemTooltip
{
    /** @var array<int, string> */
    private const array STAT_NAMES = [
        0 => 'Mana', 1 => 'Health', 3 => 'Agility', 4 => 'Strength', 5 => 'Intellect', 6 => 'Spirit', 7 => 'Stamina', 12 => 'Defense Rating', 13 => 'Dodge Rating', 14 => 'Parry Rating', 15 => 'Block Rating',
        16 => 'Hit Rating', 17 => 'Hit Rating', 18 => 'Hit Rating', 19 => 'Critical Strike Rating', 20 => 'Critical Strike Rating', 21 => 'Critical Strike Rating', 31 => 'Hit Rating', 32 => 'Critical Strike Rating',
        35 => 'Resilience Rating', 36 => 'Haste Rating', 37 => 'Expertise Rating', 38 => 'Attack Power', 43 => 'Mana per 5 sec.', 44 => 'Armor Penetration Rating', 45 => 'Spell Power', 46 => 'Health per 5 sec.', 47 => 'Spell Penetration', 48 => 'Block Value',
    ];

    /** @var array<int, string> */
    private const array SLOT_NAMES = [
        1 => 'Head', 2 => 'Neck', 3 => 'Shoulder', 4 => 'Shirt', 5 => 'Chest', 6 => 'Waist', 7 => 'Legs', 8 => 'Feet', 9 => 'Wrist', 10 => 'Hands', 11 => 'Finger', 12 => 'Trinket',
        13 => 'One-Hand', 14 => 'Shield', 15 => 'Ranged', 16 => 'Back', 17 => 'Two-Hand', 18 => 'Bag', 19 => 'Tabard', 20 => 'Chest', 21 => 'Main Hand', 22 => 'Off Hand', 23 => 'Held In Off-hand', 25 => 'Thrown', 26 => 'Ranged', 28 => 'Relic',
    ];

    /** @var array<int, string> */
    private const array ARMOR_SUBCLASSES = [0 => 'Misc', 1 => 'Cloth', 2 => 'Leather', 3 => 'Mail', 4 => 'Plate', 6 => 'Shield', 7 => 'Libram', 8 => 'Idol', 9 => 'Totem', 10 => 'Sigil'];

    /** @var array<int, string> */
    private const array WEAPON_SUBCLASSES = [
        0 => 'Axe', 1 => 'Axe', 2 => 'Bow', 3 => 'Gun', 4 => 'Mace', 5 => 'Mace', 6 => 'Polearm', 7 => 'Sword', 8 => 'Sword', 10 => 'Staff',
        13 => 'Fist Weapon', 14 => 'Misc', 15 => 'Dagger', 16 => 'Thrown', 17 => 'Spear', 18 => 'Crossbow', 19 => 'Wand', 20 => 'Fishing Pole',
    ];

    /** @var array<int, string> */
    private const array CLASS_NAMES = [
        1 => 'Warrior', 2 => 'Paladin', 3 => 'Hunter', 4 => 'Rogue', 5 => 'Priest',
        6 => 'Death Knight', 7 => 'Shaman', 8 => 'Mage', 9 => 'Warlock', 11 => 'Druid',
    ];

    /** @var array<int, string> */
    private const array RACE_NAMES = [
        1 => 'Human', 2 => 'Orc', 3 => 'Dwarf', 4 => 'Night Elf', 5 => 'Undead',
        6 => 'Tauren', 7 => 'Gnome', 8 => 'Troll', 10 => 'Blood Elf', 11 => 'Draenei',
    ];

    /** @var array<int, string> */
    private const array BONDING = [1 => 'Binds when picked up', 2 => 'Binds when equipped', 3 => 'Binds when used', 4 => 'Quest Item'];

    /** @var array<int, string> */
    private const array TRIGGER_PREFIXES = [0 => 'Use: ', 1 => 'Equip: ', 2 => 'Chance on hit: ', 4 => 'Use: ', 5 => 'Use: ', 6 => 'Teaches you '];

    /**
     * @param array<string, mixed> $item the item_template row
     * @param array<int, array<string, mixed>> $spells spell rows by spell id
     *
     * @return array{name: string, quality: int, lines: list<array{text: string, kind: string, right?: string}>}
     */
    public static function build(array $item, array $spells = []): array
    {
        return [
            'name' => (string) ($item['name'] ?? 'Unknown item'),
            'quality' => (int) ($item['Quality'] ?? 1),
            'lines' => [
                ...self::headerLines($item),
                ...self::combatLines($item),
                ...self::statLines($item),
                ...self::spellLines($item, $spells),
                ...self::footerLines($item),
            ],
        ];
    }

    /**
     * Item level, binding and uniqueness.
     *
     * @param array<string, mixed> $item
     *
     * @return list<array{text: string, kind: string}>
     */
    private static function headerLines(array $item): array
    {
        $lines = [];
        if ((int) ($item['ItemLevel'] ?? 0) > 0) {
            $lines[] = ['text' => 'Item Level ' . (int) $item['ItemLevel'], 'kind' => 'muted'];
        }
        $bonding = self::BONDING[(int) ($item['bonding'] ?? 0)] ?? '';
        if ($bonding !== '') {
            $lines[] = ['text' => $bonding, 'kind' => 'plain'];
        }
        if ((int) ($item['maxcount'] ?? 0) === 1) {
            $lines[] = [
                'text' => (int) ($item['stackable'] ?? 0) === 1 ? 'Unique-Equipped' : 'Unique',
                'kind' => 'plain',
            ];
        }

        return $lines;
    }

    /**
     * Slot and subclass, armour or weapon damage.
     *
     * @param array<string, mixed> $item
     *
     * @return list<array{text: string, kind: string, right?: string}>
     */
    private static function combatLines(array $item): array
    {
        $lines = [];
        $type = self::typeParts($item);
        if ($type['text'] !== '' || $type['right'] !== '') {
            $lines[] = ['text' => $type['text'], 'kind' => 'type', 'right' => $type['right']];
        }
        if ((int) ($item['armor'] ?? 0) > 0) {
            $lines[] = ['text' => (int) $item['armor'] . ' Armor', 'kind' => 'plain'];
        }
        [$min, $max, $delay] = [(int) ($item['dmg_min1'] ?? 0), (int) ($item['dmg_max1'] ?? 0), (int) ($item['delay'] ?? 0)];
        if ($min > 0 && $max > 0 && $delay > 0) {
            $speed = $delay / 1000;
            $dps = round((($min + $max) / 2) / $speed, 1);
            $lines[] = ['text' => $min . ' - ' . $max . ' Damage', 'kind' => 'plain'];
            $lines[] = ['text' => 'Speed ' . number_format($speed, 2), 'kind' => 'plain'];
            $lines[] = ['text' => '(' . number_format($dps, 1) . ' damage per second)', 'kind' => 'muted'];
        }

        return $lines;
    }

    /**
     * @param array<string, mixed> $item
     *
     * @return list<array{text: string, kind: string}>
     */
    private static function statLines(array $item): array
    {
        $lines = [];
        for ($i = 1; $i <= 10; ++$i) {
            $type = (int) ($item['stat_type' . $i] ?? 0);
            $value = (int) ($item['stat_value' . $i] ?? 0);
            if ($type === 0 || $value === 0) {
                continue;
            }
            $name = self::STAT_NAMES[$type] ?? ('Stat ' . $type);
            $lines[] = ['text' => ($value > 0 ? '+' : '') . $value . ' ' . $name, 'kind' => 'stat'];
        }

        return $lines;
    }

    /**
     * Equip, use and teach lines from the item's spells.
     *
     * @param array<string, mixed> $item
     * @param array<int, array<string, mixed>> $spells
     *
     * @return list<array{text: string, kind: string}>
     */
    private static function spellLines(array $item, array $spells): array
    {
        $lines = [];
        for ($i = 1; $i <= 5; ++$i) {
            $spellId = (int) ($item['spellid_' . $i] ?? 0);
            $trigger = (int) ($item['spelltrigger_' . $i] ?? -1);
            $prefix = self::TRIGGER_PREFIXES[$trigger] ?? null;
            if ($spellId <= 0 || $prefix === null || !isset($spells[$spellId])) {
                continue;
            }
            $text = ArmorySpellText::formatSpellDescription($spells[$spellId], $spells);
            if ($text === '') {
                continue;
            }
            $line = $trigger === 6 && str_starts_with($text, 'Teaches you') ? $text : $prefix . $text;
            $lines[] = ['text' => $line, 'kind' => 'equip'];
        }

        return $lines;
    }

    /**
     * Durability, required level, class and race limits, sell price.
     *
     * @param array<string, mixed> $item
     *
     * @return list<array{text: string, kind: string}>
     */
    private static function footerLines(array $item): array
    {
        $lines = [];
        if ((int) ($item['MaxDurability'] ?? 0) > 0) {
            $durability = (int) $item['MaxDurability'];
            $lines[] = ['text' => 'Durability ' . $durability . ' / ' . $durability, 'kind' => 'muted'];
        }
        if ((int) ($item['RequiredLevel'] ?? 0) > 0) {
            $lines[] = ['text' => 'Requires Level ' . (int) $item['RequiredLevel'], 'kind' => 'gold'];
        }
        $classes = self::maskNames((int) ($item['AllowableClass'] ?? 0), self::CLASS_NAMES);
        if ($classes !== []) {
            $lines[] = ['text' => 'Classes: ' . implode(', ', $classes), 'kind' => 'plain'];
        }
        $races = self::maskNames((int) ($item['AllowableRace'] ?? 0), self::RACE_NAMES);
        if ($races !== []) {
            $lines[] = ['text' => (count($races) > 1 ? 'Races: ' : 'Race: ') . implode(', ', $races), 'kind' => 'plain'];
        }
        $price = (int) ($item['SellPrice'] ?? 0);
        if ($price > 0) {
            $lines[] = ['text' => 'Sell Price: ' . self::money($price), 'kind' => 'muted'];
        }

        return $lines;
    }

    private static function money(int $copper): string
    {
        $gold = intdiv($copper, 10000);
        $silver = intdiv($copper % 10000, 100);
        $rest = $copper % 100;

        return trim(
            ($gold > 0 ? $gold . 'g ' : '')
            . ($silver > 0 ? $silver . 's ' : '')
            . ($rest > 0 || ($gold === 0 && $silver === 0) ? $rest . 'c' : ''),
        );
    }

    /**
     * @param array<string, mixed> $item
     * @return array{text: string, right: string}
     */
    private static function typeParts(array $item): array
    {
        $slot = self::SLOT_NAMES[(int) ($item['InventoryType'] ?? 0)] ?? '';
        $class = (int) ($item['class'] ?? 0);
        $subclass = (int) ($item['subclass'] ?? 0);
        $sub = $class === 4
            ? (self::ARMOR_SUBCLASSES[$subclass] ?? '')
            : ($class === 2 ? (self::WEAPON_SUBCLASSES[$subclass] ?? '') : '');

        return ['text' => $slot, 'right' => $sub];
    }

    /**
     * AllowableClass/Race bitmask names (bit class-1 / race-1).
     * Zero mask or everything allowed = NO restriction line.
     * Printing "Classes: everything" is noise, not information.
     *
     * @param array<int, string> $names
     * @return list<string>
     */
    private static function maskNames(int $mask, array $names): array
    {
        if ($mask === 0) {
            return [];
        }
        $allowed = [];
        foreach ($names as $id => $name) {
            if (($mask & (1 << ($id - 1))) !== 0) {
                $allowed[] = $name;
            }
        }

        return count($allowed) === count($names) ? [] : $allowed;
    }

}
