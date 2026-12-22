<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Armory;

/**
 * Builds the WoW-style tooltip lines for one item from its
 * item_template row.
 */
final class ArmoryItemTooltip
{
    /**
     * @var array<int, string>
     */
    private const array STAT_NAMES = [
        0 => 'Mana', 1 => 'Health', 3 => 'Agility', 4 => 'Strength', 5 => 'Intellect', 6 => 'Spirit',
        7 => 'Stamina', 12 => 'Defense Rating', 13 => 'Dodge Rating', 14 => 'Parry Rating', 15 => 'Block Rating',
        16 => 'Hit Rating', 17 => 'Hit Rating', 18 => 'Hit Rating', 19 => 'Critical Strike Rating',
        20 => 'Critical Strike Rating', 21 => 'Critical Strike Rating', 31 => 'Armor Penetration Rating',
        32 => 'Spell Power', 35 => 'Resilience Rating', 36 => 'Haste Rating', 37 => 'Haste Rating',
        38 => 'Haste Rating', 43 => 'Mana per 5 sec.', 44 => 'Attack Power', 45 => 'Spell Power',
        46 => 'Health per 5 sec.', 47 => 'Spell Penetration', 48 => 'Block Value', 49 => 'Expertise Rating',
    ];

    /**
     * @var array<int, string>
     */
    private const array SLOT_NAMES = [
        1 => 'Head', 2 => 'Neck', 3 => 'Shoulder', 4 => 'Shirt', 5 => 'Chest', 6 => 'Waist', 7 => 'Legs',
        8 => 'Feet', 9 => 'Wrist', 10 => 'Hands', 11 => 'Finger', 12 => 'Trinket', 13 => 'One-Hand',
        14 => 'Shield', 15 => 'Ranged', 16 => 'Back', 17 => 'Two-Hand', 18 => 'Bag', 19 => 'Tabard',
        20 => 'Chest', 21 => 'Main Hand', 22 => 'Off Hand', 23 => 'Held In Off-hand', 25 => 'Thrown',
        26 => 'Ranged', 28 => 'Relic',
    ];

    /**
     * @var array<int, string>
     */
    private const array ARMOR_SUBCLASSES = [
        0 => 'Misc', 1 => 'Cloth', 2 => 'Leather', 3 => 'Mail', 4 => 'Plate', 6 => 'Shield',
        7 => 'Libram', 8 => 'Idol', 9 => 'Totem', 10 => 'Sigil',
    ];

    /**
     * @var array<int, string>
     */
    private const array WEAPON_SUBCLASSES = [
        0 => 'Axe', 1 => 'Axe', 2 => 'Bow', 3 => 'Gun', 4 => 'Mace', 5 => 'Mace', 6 => 'Polearm',
        7 => 'Sword', 8 => 'Sword', 10 => 'Staff', 13 => 'Fist Weapon', 14 => 'Misc',
        15 => 'Dagger', 16 => 'Thrown', 17 => 'Spear', 18 => 'Crossbow', 19 => 'Wand', 20 => 'Fishing Pole',
    ];

    /**
     * @var array<int, string>
     */
    private const array BONDING = [
        1 => 'Binds when picked up',
        2 => 'Binds when equipped',
        3 => 'Binds when used',
        4 => 'Quest Item',
    ];

    /**
     * @var array<int, string>
     */
    private const array TRIGGER_PREFIXES = [
        0 => 'Use: ',
        1 => 'Equip: ',
        2 => 'Chance on hit: ',
    ];

    /**
     * @param array<string, mixed> $item the item_template row
     * @param array<int, array<string, mixed>> $spells spell rows by spell id
     *
     * @return array{name: string, quality: int, lines: list<array{text: string, kind: string, right?: string}>}
     */
    public static function build(array $item, array $spells = []): array
    {
        $quality = (int) ($item['Quality'] ?? 1);
        $lines = [];

        if ((int) ($item['ItemLevel'] ?? 0) > 0) {
            $lines[] = ['text' => 'Item Level ' . (int) $item['ItemLevel'], 'kind' => 'muted'];
        }
        $bonding = self::BONDING[(int) ($item['bonding'] ?? 0)] ?? '';
        if ($bonding !== '') {
            $lines[] = ['text' => $bonding, 'kind' => 'plain'];
        }

        $type = self::typeParts($item);
        if ($type['text'] !== '' || $type['right'] !== '') {
            $lines[] = ['text' => $type['text'], 'kind' => 'type', 'right' => $type['right']];
        }

        if ((int) ($item['armor'] ?? 0) > 0) {
            $lines[] = ['text' => (int) $item['armor'] . ' Armor', 'kind' => 'plain'];
        }

        $min = (int) ($item['dmg_min1'] ?? 0);
        $max = (int) ($item['dmg_max1'] ?? 0);
        $delay = (int) ($item['delay'] ?? 0);
        if ($min > 0 && $max > 0 && $delay > 0) {
            $speed = $delay / 1000;
            $dps = round((($min + $max) / 2) / $speed, 1);
            $lines[] = ['text' => $min . ' - ' . $max . ' Damage', 'kind' => 'plain'];
            $lines[] = ['text' => 'Speed ' . number_format($speed, 2), 'kind' => 'plain'];
            $lines[] = ['text' => '(' . number_format($dps, 1) . ' damage per second)', 'kind' => 'muted'];
        }

        for ($i = 1; $i <= 10; ++$i) {
            $type = (int) ($item['stat_type' . $i] ?? 0);
            $value = (int) ($item['stat_value' . $i] ?? 0);
            if ($type === 0 || $value === 0) {
                continue;
            }
            $name = self::STAT_NAMES[$type] ?? ('Stat ' . $type);
            $lines[] = ['text' => ($value > 0 ? '+' : '') . $value . ' ' . $name, 'kind' => 'stat'];
        }

        for ($i = 1; $i <= 5; ++$i) {
            $spellId = (int) ($item['spellid_' . $i] ?? 0);
            $prefix = self::TRIGGER_PREFIXES[(int) ($item['spelltrigger_' . $i] ?? -1)] ?? null;
            if ($spellId <= 0 || $prefix === null || !isset($spells[$spellId])) {
                continue;
            }
            $text = self::formatSpellDescription($spells[$spellId], $spells);
            if ($text !== '') {
                $lines[] = ['text' => $prefix . $text, 'kind' => 'equip'];
            }
        }

        if ((int) ($item['MaxDurability'] ?? 0) > 0) {
            $durability = (int) $item['MaxDurability'];
            $lines[] = ['text' => 'Durability ' . $durability . ' / ' . $durability, 'kind' => 'muted'];
        }
        if ((int) ($item['RequiredLevel'] ?? 0) > 0) {
            $lines[] = ['text' => 'Requires Level ' . (int) $item['RequiredLevel'], 'kind' => 'gold'];
        }

        $price = (int) ($item['SellPrice'] ?? 0);
        if ($price > 0) {
            $gold = intdiv($price, 10000);
            $silver = intdiv($price % 10000, 100);
            $copper = $price % 100;
            $money = trim(($gold > 0 ? $gold . 'g ' : '') . ($silver > 0 ? $silver . 's ' : '') . ($copper > 0 || ($gold === 0 && $silver === 0) ? $copper . 'c' : ''));
            $lines[] = ['text' => 'Sell Price: ' . $money, 'kind' => 'muted'];
        }

        return [
            'name' => (string) ($item['name'] ?? 'Unknown item'),
            'quality' => $quality,
            'lines' => $lines,
        ];
    }

    /**
     * @param array<string, mixed> $item
     *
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
     * Substitutes the $s1..$s3 effect values into a spell description,
     * including cross-references like $60302s1 (another spell's effect)
     * when that spell was loaded. Other client variables (duration,
     * ticks) have no data here, so their tokens are dropped rather
     * than shown raw.
     *
     * @param array<string, mixed> $spell
     * @param array<int, array<string, mixed>> $spells
     */
    public static function formatSpellDescription(array $spell, array $spells = []): string
    {
        $text = (string) ($spell['descriptionLang0'] ?? '');
        $text = str_replace('$$', "\x01", $text);
        for ($i = 1; $i <= 3; ++$i) {
            $slot = $i - 1;
            $value = (int) ($spell['effectBasePoints' . $slot] ?? 0) + (int) ($spell['effectDieSides' . $slot] ?? 0);
            $text = str_replace('$s' . $i, (string) $value, $text);
        }
        $text = preg_replace_callback(
            '/\$(\d+)s(\d+)/',
            static function (array $match) use ($spells): string {
                $referenced = $spells[(int) $match[1]] ?? null;
                if ($referenced === null) {
                    return '';
                }
                $slot = (int) $match[2] - 1;

                return (string) ((int) ($referenced['effectBasePoints' . $slot] ?? 0) + (int) ($referenced['effectDieSides' . $slot] ?? 0));
            },
            $text,
        ) ?? $text;
        $text = str_replace("\x01", '$', $text);
        $text = preg_replace('/\$\d*[a-zA-Z]\d*/', '', $text) ?? $text;
        $text = preg_replace('/\s+(for|over|during)\s*([.!?])/', '$2', $text) ?? $text;
        $text = trim((string) preg_replace('/\s+/', ' ', $text));

        if ($text !== '' && !str_ends_with($text, '.') && !str_ends_with($text, '!') && !str_ends_with($text, '?')) {
            $text .= '.';
        }

        return $text;
    }
}
