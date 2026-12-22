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
    /** @var array<int, string> */
    private const array STAT_NAMES = [
        0 => 'Mana', 1 => 'Health', 3 => 'Agility', 4 => 'Strength', 5 => 'Intellect', 6 => 'Spirit', 7 => 'Stamina', 12 => 'Defense Rating', 13 => 'Dodge Rating', 14 => 'Parry Rating', 15 => 'Block Rating',
        16 => 'Hit Rating', 17 => 'Hit Rating', 18 => 'Hit Rating', 19 => 'Critical Strike Rating', 20 => 'Critical Strike Rating', 21 => 'Critical Strike Rating', 31 => 'Armor Penetration Rating', 32 => 'Spell Power',
        35 => 'Resilience Rating', 36 => 'Haste Rating', 37 => 'Haste Rating', 38 => 'Haste Rating', 43 => 'Mana per 5 sec.', 44 => 'Attack Power', 45 => 'Spell Power', 46 => 'Health per 5 sec.', 47 => 'Spell Penetration', 48 => 'Block Value', 49 => 'Expertise Rating',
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
        [$min, $max, $delay] = [(int) ($item['dmg_min1'] ?? 0), (int) ($item['dmg_max1'] ?? 0), (int) ($item['delay'] ?? 0)];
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

        return ['name' => (string) ($item['name'] ?? 'Unknown item'), 'quality' => $quality, 'lines' => $lines];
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
     * Substitutes effect values, arithmetic expressions and cross-spell
     * references into a spell description. Client-only tokens (duration,
     * ticks, radius, proc chance) are resolved from the spell row when it
     * carries the data, and dropped with their clause fragment otherwise.
     *
     * @param array<string, mixed> $spell
     * @param array<int, array<string, mixed>> $spells
     */
    public static function formatSpellDescription(array $spell, array $spells = []): string
    {
        $text = str_replace('$$', "\x01", (string) ($spell['descriptionLang0'] ?? ''));
        $values = self::effectValues($spell);
        $last = null;
        $text = preg_replace_callback('/\$[lg]([^;]*);/', static fn (array $m): string => explode(':', $m[1])[0], $text) ?? $text;
        $text = preg_replace_callback('/\$([\/*])(-?\d+(?:\.\d+)?);(\d*[a-zA-Z]\d*)/', static function (array $m) use ($values): string {
            if (preg_match('/^[sSmM](\d+)$/', $m[3], $own) !== 1) {
                return '';
            }
            $operand = $values[(int) $own[1] - 1] ?? null;
            $factor = (float) $m[2];
            if ($operand === null || ($m[1] === '/' && $factor === 0.0)) {
                return '';
            }
            return self::formatNumber($m[1] === '/' ? $operand / $factor : $operand * $factor);
        }, $text) ?? $text;
        $text = preg_replace_callback('/\$(\d+)([sSmMdDoOtTxX])(\d*)/', static function (array $m) use ($spells): string {
            $referenced = $spells[(int) $m[1]] ?? null;
            $kind = strtolower($m[2]);
            if ($referenced === null) {
                return $kind === 's' || $kind === 'm' ? 'some' : '';
            }
            if ($kind === 'd') {
                return self::clientToken($referenced, 'd', 1);
            }
            $value = self::effectValues($referenced)[(int) ($m[3] !== '' ? $m[3] : 1) - 1] ?? null;
            return $value === null ? 'some' : self::formatNumber($value);
        }, $text) ?? $text;
        $text = preg_replace_callback('/\$([sSmM])(\d+)/', static function (array $m) use ($values, &$last): string {
            $slot = (int) $m[2] - 1;
            if (!isset($values[$slot])) {
                return '';
            }
            return self::formatNumber($last = $values[$slot]);
        }, $text) ?? $text;
        $text = preg_replace_callback('/\$\{([^{}]*)\}/', static function (array $m) use (&$last): string {
            $expression = $m[1];
            if (str_contains($expression, '$')) {
                return '';
            }
            if (preg_match('/^[+\-*\/]/', $expression) === 1) {
                if ($last === null) {
                    return '';
                }
                $expression = self::formatNumber($last) . $expression;
            }
            $result = self::evaluateArithmetic($expression);
            if ($result === null) {
                return '';
            }
            return self::formatNumber($last = $result);
        }, $text) ?? $text;
        $text = preg_replace_callback('/\$([+\-*\/])(\d+(?:\.\d+)?)/', static function (array $m) use (&$last): string {
            if ($last === null) {
                return '';
            }
            $operand = (float) $m[2];
            $last = match ($m[1]) {
                '+' => $last + $operand,
                '-' => $last - $operand,
                '*' => $last * $operand,
                default => $operand === 0.0 ? $last : $last / $operand,
            };
            return self::formatNumber($last);
        }, $text) ?? $text;
        $text = preg_replace_callback('/\$([dDtToOrRxXpPqQaAeE])(\d*)(?![a-zA-Z])/', static fn (array $m): string => match (strtolower($m[1])) {
            'd' => self::clientToken($spell, 'd', 1),
            't' => self::clientToken($spell, 't', (int) ($m[2] !== '' ? $m[2] : 1)),
            default => '',
        }, $text) ?? $text;
        $text = preg_replace('/\$[a-zA-Z0-9<>]*/', '', $text) ?? $text;
        $text = self::tidy(str_replace("\x01", '$', $text));
        return $text !== '' && preg_match('/[.!?]$/', $text) !== 1 ? $text . '.' : $text;
    }

    /**
     * @param array<string, mixed> $spell
     * @return array<int, float>
     */
    private static function effectValues(array $spell): array
    {
        $values = [];
        foreach (range(0, 2) as $slot) {
            if (isset($spell['effectBasePoints' . $slot])) {
                $values[$slot] = (float) ((int) $spell['effectBasePoints' . $slot] + (int) ($spell['effectDieSides' . $slot] ?? 0));
            }
        }

        return $values;
    }

    private static function evaluateArithmetic(string $expression): ?float
    {
        $expression = str_replace(['+-', '--'], ['-', '+'], preg_replace('/\s+/', '', $expression) ?? $expression);
        if (preg_match('/[^0-9.+\-*\/]/', $expression) === 1) {
            return null;
        }
        foreach (['/(\d+(?:\.\d+)?)([\/\*])(-?\d+(?:\.\d+)?)/', '/(\d+(?:\.\d+)?)([+\-])(\d+(?:\.\d+)?)/'] as $pattern) {
            while (preg_match($pattern, $expression, $m) === 1) {
                $value = match ($m[2]) {
                    '*' => (float) $m[1] * (float) $m[3],
                    '/' => (float) $m[3] === 0.0 ? null : (float) $m[1] / (float) $m[3],
                    '+' => (float) $m[1] + (float) $m[3],
                    default => (float) $m[1] - (float) $m[3],
                };
                if ($value === null) {
                    return null;
                }
                $expression = substr_replace($expression, self::formatNumber($value), (int) strpos($expression, $m[0]), strlen($m[0]));
            }
        }

        return is_numeric($expression) ? (float) $expression : null;
    }

    private static function formatNumber(float $value): string
    {
        return abs($value - round($value)) < 0.000001
            ? (string) (int) round($value)
            : rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }

    /**
     * @param array<string, mixed> $spell
     */
    private static function clientToken(array $spell, string $kind, int $slot): string
    {
        $milliseconds = (int) ($spell['Duration'] ?? $spell['duration'] ?? 0);
        if ($kind === 'd') {
            return $milliseconds > 0 ? self::formatNumber($milliseconds / 1000) . ' sec' : '';
        }
        $ticks = (int) ($spell['ticks'] ?? 0);
        $amplitude = (int) ($spell['EffectAmplitude' . ($slot - 1)] ?? 0);
        if ($ticks <= 0 && $milliseconds > 0 && $amplitude > 0) {
            $ticks = intdiv($milliseconds, $amplitude);
        }

        return $ticks > 0 ? (string) $ticks : '';
    }

    private static function tidy(string $text): string
    {
        $text = preg_replace('/(?<=\s|^)%/', '', $text) ?? $text;
        $text = preg_replace('/\bhas a\s+chance\b/i', 'has a chance', $text) ?? $text;
        $text = preg_replace('/\s+(?:for|over|during|within|after|every)\s+(?:sec(?:ond)?s?|min(?:ute)?s?)?\s*(?=[.!?,;]|$)/i', '', $text) ?? $text;
        $text = preg_replace('/\s+(?:by|for|over|of|with|to)\s*(?=[.!?,;]|$)/i', '', $text) ?? $text;
        $text = preg_replace('/\b(\d+(?:\.\d+)?) sec\s+sec\b/i', '$1 sec', $text) ?? $text;
        $text = preg_replace('/\s+/', ' ', $text) ?? $text;
        $text = preg_replace('/\s+([.!?,;])/', '$1', $text) ?? $text;

        return ltrim(trim($text), ',;.');
    }
}
