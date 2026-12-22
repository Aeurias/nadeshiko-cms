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
use App\Armory\ArmoryGlyphs;
use App\Armory\ArmoryTalents;
use PDO;
use PHPUnit\Framework\TestCase;

final class ArmoryTalentsTest extends TestCase
{
    private string $dbcDir;

    private ArmoryTalents $talents;

    private ArmoryGlyphs $glyphs;

    protected function setUp(): void
    {
        $characters = new PDO('sqlite::memory:');
        $characters->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $characters->exec('ATTACH DATABASE ":memory:" AS acore_auth');
        $characters->exec('CREATE TABLE characters (guid INTEGER PRIMARY KEY, name TEXT, class INTEGER)');
        $characters->exec("INSERT INTO characters VALUES (2139, 'Hjuluihags', 4)");
        $characters->exec('CREATE TABLE character_talent (guid INTEGER, spell INTEGER, specMask INTEGER)');
        $characters->exec('INSERT INTO character_talent VALUES (2139, 101, 1)');
        $characters->exec(
            'CREATE TABLE character_glyphs (guid INTEGER, talentGroup INTEGER, glyph1 INTEGER, glyph2 INTEGER,'
            . ' glyph3 INTEGER, glyph4 INTEGER, glyph5 INTEGER, glyph6 INTEGER)',
        );
        $characters->exec('INSERT INTO character_glyphs VALUES (2139, 0, 5000, 5001, 0, 0, 0, 0)');
        $characters->exec('INSERT INTO character_glyphs VALUES (2139, 1, 5002, 5004, 0, 0, 0, 7777)');

        $this->dbcDir = sys_get_temp_dir() . '/armory-talents-' . bin2hex(random_bytes(4));
        mkdir($this->dbcDir);
        $this->writeFixture('SpellIcon_3.3.5_12340.csv', [
            'ID,TextureFilename',
            '10,Interface\Icons\Ability_Rogue_SinisterStrike',
            '20,Interface\Icons\Spell_Shadow_Shadowform',
            '30,Interface\Icons\Ability_Warrior_Charge',
        ]);
        $this->writeFixture('TalentTab_3.3.5_12340.csv', [
            'ID,Name_lang[0],SpellIconID,ClassMask',
            '1,Assassination,20,8',
            '2,Combat,999,8',
            '3,Arms,30,1',
            '4,Feral,30,24',
        ]);
        $this->writeFixture('Talent_3.3.5_12340.csv', [
            'ID,TabID,TierID,ColumnIndex,SpellRank[0],SpellRank[1],SpellRank[2],SpellRank[3],SpellRank[4],PrereqTalent[0]',
            '11,1,1,2,100,101,102,0,0,0',
            '12,1,3,0,0,0,0,0,0,0',
            '13,1,1,1,300,301,0,0,0,0',
            '14,1,2,3,400,0,0,0,0,0',
            '15,2,2,1,200,0,0,0,0,0',
            '16,3,1,0,300,0,0,0,0,0',
            '17,1,4,1,600,0,0,0,0,0',
        ]);
        $this->writeFixture('Spell_armory.csv', [
            'ID,Name_lang[0],Description_lang[0],SpellIconID,EffectBasePoints[0],EffectBasePoints[1],EffectBasePoints[2],'
            . 'EffectDieSides[0],EffectDieSides[1],EffectDieSides[2]',
            '100,Sinister Strike,Deals $s1 damage.,10,10,0,0,5,0,0',
            '101,Sinister Strike,Deals $s1 damage.,10,20,0,0,5,0,0',
            '102,Sinister Strike,Deals $s1 damage.,10,30,0,0,5,0,0',
            '200,Evasion,Increases dodge by $s1%.,20,50,0,0,0,0,0',
            '300,Riposte,Causes $s1 damage.,30,7,0,0,3,0,0',
            '301,Riposte,Causes $s1 damage.,30,14,0,0,3,0,0',
            '500,Glyph of Sinister Strike,Increases damage.,10,0,0,0,0,0,0',
            '501,Glyph of Evasion,Increases dodge.,20,0,0,0,0,0,0',
            '503,Glyph of Nothing,Does nothing.,999,0,0,0,0,0,0',
            '600,,,10,0,0,0,0,0,0',
        ]);
        $this->writeFixture('GlyphProperties_3.3.5_12340.csv', [
            'ID,SpellID',
            '5000,500',
            '5001,501',
            '5002,502',
            '5004,503',
        ]);

        $dbc = new ArmoryDbc($this->dbcDir);
        $armory = new Armory(
            $dbc,
            $characters,
            new PDO('sqlite::memory:'),
            'Realm',
            '1',
            null,
            '/assets/armory',
            '/icons',
        );
        $queries = new PdoArmoryCharacterRepository($armory, $dbc);
        $this->talents = new ArmoryTalents($dbc);
        $this->glyphs = new ArmoryGlyphs($dbc, $queries);
    }

    protected function tearDown(): void
    {
        $files = glob($this->dbcDir . '/*');
        array_map('unlink', $files === false ? [] : $files);
        rmdir($this->dbcDir);
    }

    /**
     * @param list<string> $lines
     */
    private function writeFixture(string $file, array $lines): void
    {
        file_put_contents($this->dbcDir . '/' . $file, implode("\n", $lines));
    }

    /**
     * @param array<string, mixed> $tree
     *
     * @return array<string, array{rank: int, maxRank: int, spell: int, icon: string, tooltip: mixed}>
     */
    private static function talentsByPosition(array $tree): array
    {
        $talents = $tree['talents'];
        self::assertIsArray($talents);
        $byPosition = [];
        foreach ($talents as $talent) {
            self::assertIsArray($talent);
            $byPosition[(int) $talent['column'] . ':' . (int) $talent['row']] = [
                'rank' => (int) $talent['rank'],
                'maxRank' => (int) $talent['maxRank'],
                'spell' => (int) $talent['spell'],
                'icon' => (string) $talent['icon'],
                'tooltip' => $talent['tooltip'],
            ];
        }

        return $byPosition;
    }

    public function testTreesGroupTalentsPerTabAndFilterByClassMask(): void
    {
        $trees = $this->talents->trees(4);

        self::assertCount(2, $trees);
        self::assertSame(['Assassination', 'Combat'], array_column($trees, 'name'));
        self::assertSame('spell_shadow_shadowform', $trees[0]['icon']);
        self::assertSame('', $trees[1]['icon']);

        $spells = $trees[0]['spells'];
        self::assertIsArray($spells);
        self::assertCount(5, $spells);
        self::assertSame(11, $spells[0]['id'] ?? null);
        self::assertSame('ability_rogue_sinisterstrike', $spells[0]['icon'] ?? null);
        self::assertSame('', $spells[3]['icon'] ?? null);
    }

    public function testSpecTreesCountsRanksAndPointsPerTree(): void
    {
        $trees = $this->talents->specTrees(4, [100, 101, 200]);

        self::assertSame(2, $trees[0]['points']);
        self::assertSame(1, $trees[1]['points']);

        $talents = self::talentsByPosition($trees[0]);
        self::assertSame(2, $talents['2:1']['rank']);
        self::assertSame(3, $talents['2:1']['maxRank']);
        self::assertSame(100, $talents['2:1']['spell']);
        self::assertSame(0, $talents['0:3']['rank']);
        self::assertSame(0, $talents['0:3']['maxRank']);
        self::assertSame(0, $talents['0:3']['spell']);
        self::assertSame(0, $talents['1:1']['rank']);
        self::assertSame(2, $talents['1:1']['maxRank']);
    }

    public function testSpecTreesDetectsFullRankAndALearnedRankWithMissingLowerRanks(): void
    {
        $full = self::talentsByPosition($this->talents->specTrees(4, [100, 101, 102])[0]);
        self::assertSame(3, $full['2:1']['rank']);

        $gapped = self::talentsByPosition($this->talents->specTrees(4, [102])[0]);
        self::assertSame(3, $gapped['2:1']['rank']);

        $partial = self::talentsByPosition($this->talents->specTrees(4, [101])[0]);
        self::assertSame(2, $partial['2:1']['rank']);
    }

    public function testSpecTreesHandlesTalentsWithoutRanksOrSpellRows(): void
    {
        $talents = self::talentsByPosition($this->talents->specTrees(4, [])[0]);

        self::assertSame(0, $talents['0:3']['rank']);
        self::assertSame(0, $talents['0:3']['maxRank']);
        self::assertSame(0, $talents['0:3']['spell']);
        self::assertNull($talents['0:3']['tooltip']);
        self::assertSame(1, $talents['3:2']['maxRank']);
        self::assertNull($talents['3:2']['tooltip']);
        self::assertNull($talents['1:4']['tooltip']);

        self::assertSame([], $this->talents->specTrees(11, []));
    }

    public function testTalentTooltipDescribesTheCurrentRank(): void
    {
        $talents = self::talentsByPosition($this->talents->specTrees(4, [101])[0]);

        $tooltip = $talents['2:1']['tooltip'];
        self::assertIsArray($tooltip);
        self::assertSame('Sinister Strike', $tooltip['name']);
        self::assertSame('Rank 2/3', $tooltip['rank']);
        self::assertSame('Deals 21 damage.', $tooltip['description']);

        $unlearned = $talents['1:1']['tooltip'];
        self::assertIsArray($unlearned);
        self::assertSame('Rank 0/2', $unlearned['rank']);
        self::assertSame('Causes 8 damage.', $unlearned['description']);
    }

    public function testGlyphSpellsGroupByTalentGroupAndFallBackForMissingSpells(): void
    {
        self::assertSame([
            [
                ['id' => 500, 'name' => 'Glyph of Sinister Strike', 'icon' => 'ability_rogue_sinisterstrike', 'kind' => 'Major'],
                ['id' => 501, 'name' => 'Glyph of Evasion', 'icon' => 'spell_shadow_shadowform', 'kind' => 'Major'],
            ],
            [
                ['id' => 502, 'name' => 'Spell #502', 'icon' => '', 'kind' => 'Major'],
                ['id' => 503, 'name' => 'Glyph of Nothing', 'icon' => '', 'kind' => 'Major'],
            ],
        ], $this->glyphs->glyphSpells(2139));
    }

    public function testGlyphSpellsReturnsBothGroupsEmptyForACharacterWithoutGlyphs(): void
    {
        self::assertSame([[], []], $this->glyphs->glyphSpells(9999));
    }

    public function testIconNameNormalisesDbcTexturePaths(): void
    {
        self::assertSame('ability_rogue_sinisterstrike', ArmoryTalents::iconName('Interface\\Icons\\Ability_Rogue_SinisterStrike'));
        self::assertSame('spell_fire_fireball', ArmoryTalents::iconName('Interface\\Spellbook\\Spell_Fire_Fireball'));
        self::assertSame('achievement_leader_thrall', ArmoryTalents::iconName('Interface\\Icons\\achievement_leader_ thrall'));
        self::assertSame('some_double', ArmoryTalents::iconName('Interface\\Icons\\Some__Double'));
        self::assertSame('trailing', ArmoryTalents::iconName('Interface\\Icons\\Trailing...'));
        self::assertSame('leading', ArmoryTalents::iconName('Interface\\Icons\\ .Leading'));
        self::assertSame('foo_bar', ArmoryTalents::iconName('Foo_Bar'));
    }
}
