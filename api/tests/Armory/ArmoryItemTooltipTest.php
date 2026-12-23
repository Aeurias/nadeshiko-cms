<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Armory;

use App\Armory\ArmoryItemTooltip;
use App\Armory\ArmorySpellText;
use PHPUnit\Framework\TestCase;

final class ArmoryItemTooltipTest extends TestCase
{
    public function testNamesTheCombinedItemStatIds(): void
    {
        $tooltip = ArmoryItemTooltip::build([
            'name' => 'Ring of Proved Ids',
            'Quality' => 4,
            'ItemLevel' => 200,
            'stat_type1' => 31,
            'stat_value1' => 40,
            'stat_type2' => 32,
            'stat_value2' => 41,
            'stat_type3' => 37,
            'stat_value3' => 42,
            'stat_type4' => 38,
            'stat_value4' => 43,
            'stat_type5' => 44,
            'stat_value5' => 44,
            'stat_type6' => 45,
            'stat_value6' => 45,
        ]);

        self::assertSame([
            ['text' => 'Item Level 200', 'kind' => 'muted'],
            ['text' => '+40 Hit Rating', 'kind' => 'stat'],
            ['text' => '+41 Critical Strike Rating', 'kind' => 'stat'],
            ['text' => '+42 Expertise Rating', 'kind' => 'stat'],
            ['text' => '+43 Attack Power', 'kind' => 'stat'],
            ['text' => '+44 Armor Penetration Rating', 'kind' => 'stat'],
            ['text' => '+45 Spell Power', 'kind' => 'stat'],
        ], $tooltip['lines']);
    }

    public function testBuildsArmorTooltipLines(): void
    {
        $tooltip = ArmoryItemTooltip::build([
            'name' => 'Helm of Cheated Fate',
            'Quality' => 4,
            'ItemLevel' => 200,
            'bonding' => 1,
            'InventoryType' => 1,
            'class' => 4,
            'subclass' => 2,
            'armor' => 443,
            'stat_type1' => 3,
            'stat_value1' => 78,
            'stat_type2' => 7,
            'stat_value2' => 67,
            'stat_type3' => 36,
            'stat_value3' => 55,
            'MaxDurability' => 60,
            'RequiredLevel' => 80,
            'SellPrice' => 50776,
        ]);

        self::assertSame('Helm of Cheated Fate', $tooltip['name']);
        self::assertSame(4, $tooltip['quality']);
        self::assertSame([
            ['text' => 'Item Level 200', 'kind' => 'muted'],
            ['text' => 'Binds when picked up', 'kind' => 'plain'],
            ['text' => 'Head', 'kind' => 'type', 'right' => 'Leather'],
            ['text' => '443 Armor', 'kind' => 'plain'],
            ['text' => '+78 Agility', 'kind' => 'stat'],
            ['text' => '+67 Stamina', 'kind' => 'stat'],
            ['text' => '+55 Haste Rating', 'kind' => 'stat'],
            ['text' => 'Durability 60 / 60', 'kind' => 'muted'],
            ['text' => 'Requires Level 80', 'kind' => 'gold'],
            ['text' => 'Sell Price: 5g 7s 76c', 'kind' => 'muted'],
        ], $tooltip['lines']);
    }

    public function testBuildsWeaponDamageAndSpeed(): void
    {
        $tooltip = ArmoryItemTooltip::build([
            'name' => 'Test Blade',
            'Quality' => 3,
            'ItemLevel' => 0,
            'bonding' => 0,
            'InventoryType' => 21,
            'class' => 2,
            'subclass' => 7,
            'armor' => 0,
            'dmg_min1' => 100,
            'dmg_max1' => 200,
            'delay' => 2600,
            'RequiredLevel' => 0,
            'SellPrice' => 0,
        ]);

        self::assertContains(['text' => '100 - 200 Damage', 'kind' => 'plain'], $tooltip['lines']);
        self::assertContains(['text' => 'Speed 2.60', 'kind' => 'plain'], $tooltip['lines']);
        self::assertContains(['text' => '(57.7 damage per second)', 'kind' => 'muted'], $tooltip['lines']);
    }

    public function testAddsEquipAndUseSpellLines(): void
    {
        $tooltip = ArmoryItemTooltip::build([
            'name' => 'Drake-Champion\'s Bracers',
            'Quality' => 4,
            'bonding' => 2,
            'InventoryType' => 9,
            'class' => 4,
            'subclass' => 2,
            'spellid_1' => 39708,
            'spelltrigger_1' => 1,
            'spellid_2' => 12345,
            'spelltrigger_2' => 0,
        ], [
            39708 => [
                'descriptionLang0' => 'Increases attack power by $s1.',
                'effectBasePoints0' => 115,
                'effectDieSides0' => 1,
            ],
            12345 => [
                'descriptionLang0' => 'Restores $s1 health over $d sec',
                'effectBasePoints0' => 499,
                'effectDieSides0' => 1,
            ],
        ]);

        self::assertContains(['text' => 'Binds when equipped', 'kind' => 'plain'], $tooltip['lines']);
        self::assertContains(['text' => 'Wrist', 'kind' => 'type', 'right' => 'Leather'], $tooltip['lines']);
        self::assertContains(['text' => 'Equip: Increases attack power by 116.', 'kind' => 'equip'], $tooltip['lines']);
        self::assertContains(['text' => 'Use: Restores 500 health.', 'kind' => 'equip'], $tooltip['lines']);
    }

    public function testResolvesCrossSpellEffectReferences(): void
    {
        $tooltip = ArmoryItemTooltip::build([
            'name' => 'Meteorite Whetstone',
            'Quality' => 4,
            'bonding' => 1,
            'InventoryType' => 12,
            'class' => 0,
            'spellid_1' => 33648,
            'spelltrigger_1' => 1,
        ], [
            33648 => [
                'descriptionLang0' => 'Your melee and ranged attacks have a chance to increase your haste rating by $60302s1 for $60302d1.',
                'effectBasePoints0' => 0,
                'effectDieSides0' => 1,
            ],
            60302 => [
                'descriptionLang0' => 'Increases haste rating by $s1.',
                'effectBasePoints0' => 443,
                'effectDieSides0' => 1,
            ],
        ]);

        self::assertContains(
            ['text' => 'Equip: Your melee and ranged attacks have a chance to increase your haste rating by 444.', 'kind' => 'equip'],
            $tooltip['lines'],
        );
    }

    public function testSkipsZeroStats(): void
    {
        $tooltip = ArmoryItemTooltip::build([
            'name' => 'Plain Band',
            'Quality' => 1,
            'stat_type1' => 0,
            'stat_value1' => 10,
            'stat_type2' => 3,
            'stat_value2' => 0,
        ]);

        self::assertSame([], $tooltip['lines']);
    }

    public function testEvaluatesArithmeticAgainstPreviousValue(): void
    {
        $text = ArmorySpellText::formatSpellDescription([
            'descriptionLang0' => 'Causes $s1 damage, or ${*1.44} on a critical strike.',
            'effectBasePoints0' => 99,
            'effectDieSides0' => 0,
        ]);

        self::assertSame('Causes 100 damage, or 144 on a critical strike.', $text);
    }

    public function testDividesEffectValue(): void
    {
        $text = ArmorySpellText::formatSpellDescription([
            'descriptionLang0' => 'Reduces the casting time by $/1000;S1 sec.',
            'effectBasePoints0' => 1499,
            'effectDieSides0' => 0,
        ]);

        self::assertSame('Reduces the casting time by 1.5 sec.', $text);
    }

    public function testDropsDurationAndTickTokens(): void
    {
        $text = ArmorySpellText::formatSpellDescription([
            'descriptionLang0' => 'Restores $s1 health over $d sec, ticking every $t1 sec.',
            'effectBasePoints0' => 499,
            'effectDieSides0' => 1,
        ]);

        self::assertSame('Restores 500 health.', $text);
    }

    public function testTreatsEffectIndexAsWholeNumber(): void
    {
        $text = ArmorySpellText::formatSpellDescription([
            'descriptionLang0' => 'Causes $s10 damage and $s1 healing.',
            'effectBasePoints0' => 49,
            'effectDieSides0' => 1,
        ]);

        self::assertSame('Causes damage and 50 healing.', $text);
    }

    public function testDropsNamedTokensCleanly(): void
    {
        $text = ArmorySpellText::formatSpellDescription([
            'descriptionLang0' => 'Causes $AP damage and $h% healing.',
        ]);

        self::assertSame('Causes damage and healing.', $text);
    }

    public function testLeavesNeutralWordForUnknownCrossSpell(): void
    {
        $text = ArmorySpellText::formatSpellDescription([
            'descriptionLang0' => 'Increases haste rating by $60302s1 for $60302d1.',
        ]);

        self::assertSame('Increases haste rating by some.', $text);
    }

    public function testRendersUseAndLearnSpellTriggers(): void
    {
        $tooltip = ArmoryItemTooltip::build([
            'name' => 'Tome of Tricks',
            'spellid_1' => 1001,
            'spelltrigger_1' => 4,
            'spellid_2' => 1002,
            'spelltrigger_2' => 5,
            'spellid_3' => 1003,
            'spelltrigger_3' => 6,
        ], [
            1001 => ['descriptionLang0' => 'Grants $s1 armor.', 'effectBasePoints0' => 9, 'effectDieSides0' => 1],
            1002 => ['descriptionLang0' => 'Grants $s1 haste.', 'effectBasePoints0' => 19, 'effectDieSides0' => 1],
            1003 => ['descriptionLang0' => 'Fireball.'],
        ]);

        self::assertContains(['text' => 'Use: Grants 10 armor.', 'kind' => 'equip'], $tooltip['lines']);
        self::assertContains(['text' => 'Use: Grants 20 haste.', 'kind' => 'equip'], $tooltip['lines']);
        self::assertContains(['text' => 'Teaches you Fireball.', 'kind' => 'equip'], $tooltip['lines']);
    }

    public function testUsesMinimumForSAndMaximumForM(): void
    {
        $text = ArmorySpellText::formatSpellDescription([
            'descriptionLang0' => 'Deals $s1 to $m1 damage.',
            'effectBasePoints0' => 49,
            'effectDieSides0' => 26,
        ]);

        self::assertSame('Deals 50 to 75 damage.', $text);
    }

    public function testEvaluatesChainedArithmeticLeftToRight(): void
    {
        $text = ArmorySpellText::formatSpellDescription([
            'descriptionLang0' => 'Value ${1-2+3}.',
        ]);

        self::assertSame('Value 2.', $text);
    }

    public function testAddsUniqueAndClassRaceRestrictions(): void
    {
        $tooltip = ArmoryItemTooltip::build([
            'name' => 'Bound Trinket',
            'Quality' => 4,
            'maxcount' => 1,
            'stackable' => 1,
            'AllowableClass' => 264,
            'AllowableRace' => 130,
        ]);

        self::assertContains(['text' => 'Unique-Equipped', 'kind' => 'plain'], $tooltip['lines']);
        self::assertContains(['text' => 'Classes: Rogue, Warlock', 'kind' => 'plain'], $tooltip['lines']);
        self::assertContains(['text' => 'Races: Orc, Troll', 'kind' => 'plain'], $tooltip['lines']);
    }
}
