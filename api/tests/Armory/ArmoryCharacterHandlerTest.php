<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Armory;

use App\App\Http\ArmoryCharacterHandler;
use DateTimeImmutable;
use App\Tests\Auth\InMemorySessionRepository;
use App\Tests\App\Support\ArmoryFakeTurnstile;
use App\Tests\App\Support\ArmoryFakeBotExclusionRepository;
use App\Session\SessionService;
use App\Characters\BotExclusionService;
use App\Auth\TokenService;
use App\App\Http\ProfileSessionResolver;
use App\App\Http\AuthPageRenderer;
use App\Armory\Armory;
use App\Armory\ArmoryCharacterRepositoryInterface;
use App\Armory\PdoArmoryCharacterRepository;
use App\Armory\ArmoryDbc;
use App\Session\CsrfService;
use App\Settings\SettingsEncryption;
use App\Settings\SiteSettingsService;
use App\Tests\App\Support\AdminSettingsFakeSettingsRepository;
use App\App\Http\HttpSupport;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

final class ArmoryCharacterHandlerTest extends TestCase
{
    private PDO $characters;

    private PDO $world;

    private string $dbcDir;

    private AdminSettingsFakeSettingsRepository $settingsRepository;

    private SiteSettingsService $settings;

    private ?string $previousAppEnv = null;

    /**
     * @var array{template: ?string, data: array<string, mixed>}
     */
    private array $rendered = ['template' => null, 'data' => []];

    protected function setUp(): void
    {
        $this->characters = new PDO('sqlite::memory:');
        $this->characters->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->characters->exec('ATTACH DATABASE ":memory:" AS acore_auth');
        $this->characters->exec(
            'CREATE TABLE characters (guid INTEGER PRIMARY KEY, account INTEGER, name TEXT, race INTEGER, class INTEGER,'
            . ' gender INTEGER, level INTEGER, skin INTEGER, face INTEGER, hairStyle INTEGER, hairColor INTEGER,'
            . ' facialStyle INTEGER, playerFlags INTEGER, online INTEGER, totaltime INTEGER, deleteInfos_Account INTEGER)',
        );
        $this->characters->exec('CREATE TABLE guild_member (guid INTEGER, guildid INTEGER, rank INTEGER)');
        $this->characters->exec('CREATE TABLE guild (guildid INTEGER PRIMARY KEY, name TEXT)');
        $this->characters->exec('CREATE TABLE acore_auth.account_access (id INTEGER, RealmID INTEGER, gmlevel INTEGER)');
        $this->characters->exec('CREATE TABLE item_instance (guid INTEGER, itemEntry INTEGER, flags INTEGER, enchantments TEXT, randomPropertyId INTEGER)');
        $this->characters->exec('CREATE TABLE character_inventory (guid INTEGER, bag INTEGER, slot INTEGER, item INTEGER)');
        $this->characters->exec(
            "INSERT INTO characters VALUES (2139, 7, 'Hjuluihags', 3, 4, 0, 80, 4, 1, 2, 3, 0, 0, 1, 90061, NULL)",
        );
        $this->characters->exec("INSERT INTO guild VALUES (21, 'Yuru Camp')");
        $this->characters->exec('INSERT INTO guild_member VALUES (2139, 21, 0)');
        $this->characters->exec('INSERT INTO item_instance VALUES (500, 1234, 0, "3789 0 0", 0)');
        $this->characters->exec('CREATE TABLE character_stats (guid INTEGER, maxhealth INTEGER, strength INTEGER, agility INTEGER, stamina INTEGER, intellect INTEGER, spirit INTEGER, armor INTEGER, resHoly INTEGER, resFire INTEGER, resNature INTEGER, resFrost INTEGER, resShadow INTEGER, resArcane INTEGER, blockPct REAL, dodgePct REAL, parryPct REAL, critPct REAL, rangedCritPct REAL, spellCritPct REAL, attackPower INTEGER, rangedAttackPower INTEGER, spellPower INTEGER, resilience INTEGER)');
        $this->characters->exec('INSERT INTO character_stats VALUES (2139, 21420, 151, 1820, 2145, 92, 110, 6420, 0, 0, 0, 0, 0, 0, 5, 5, 5, 5, 5, 5, 100, 50, 75, 0)');
        $this->characters->exec('INSERT INTO character_inventory VALUES (2139, 0, 4, 500)');

        $this->world = new PDO('sqlite::memory:');
        $world = $this->world;
        $world->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $world->exec(
            'CREATE TABLE item_template (entry INTEGER, name TEXT, Quality INTEGER, ItemLevel INTEGER, class INTEGER,'
            . ' subclass INTEGER, InventoryType INTEGER, armor INTEGER, dmg_min1 REAL, dmg_max1 REAL, delay INTEGER,'
            . ' stat_type1 INTEGER, stat_value1 INTEGER, stat_type2 INTEGER, stat_value2 INTEGER, stat_type3 INTEGER,'
            . ' stat_value3 INTEGER, stat_type4 INTEGER, stat_value4 INTEGER, stat_type5 INTEGER, stat_value5 INTEGER,'
            . ' stat_type6 INTEGER, stat_value6 INTEGER, stat_type7 INTEGER, stat_value7 INTEGER, stat_type8 INTEGER,'
            . ' stat_value8 INTEGER, stat_type9 INTEGER, stat_value9 INTEGER, stat_type10 INTEGER, stat_value10 INTEGER,'
            . ' MaxDurability INTEGER, RequiredLevel INTEGER, SellPrice INTEGER, bonding INTEGER, maxcount INTEGER, stackable INTEGER, AllowableClass INTEGER, AllowableRace INTEGER,'
            . ' spellid_1 INTEGER, spelltrigger_1 INTEGER, spellid_2 INTEGER, spelltrigger_2 INTEGER,'
            . ' spellid_3 INTEGER, spelltrigger_3 INTEGER, spellid_4 INTEGER, spelltrigger_4 INTEGER,'
            . ' spellid_5 INTEGER, spelltrigger_5 INTEGER)',
        );
        $world->exec(
            "INSERT INTO item_template (entry, name, Quality, ItemLevel, class, subclass, InventoryType, armor, dmg_min1, dmg_max1, delay,"
            . ' MaxDurability, RequiredLevel, SellPrice, bonding, spellid_1, spelltrigger_1)'
            . " VALUES (1234, 'Test Blade', 3, 60, 2, 7, 13, 0, 10, 20, 1500, 75, 1, 12345, 1, 0, 0)",
        );


        $this->dbcDir = sys_get_temp_dir() . '/armory-handler-' . bin2hex(random_bytes(4));
        mkdir($this->dbcDir);
        file_put_contents($this->dbcDir . '/ItemDisplayInfo_3.3.5_12340.csv', "ID,InventoryIcon[0]\n555,inv_sword_01\n");
        file_put_contents($this->dbcDir . '/Item_3.3.5_12340.csv', "ID,ClassID,SubClassID,DisplayInfoID\n1234,2,7,555\n");
        $this->characters->exec('CREATE TABLE character_talent (guid INTEGER, spell INTEGER, specMask INTEGER)');
        $this->characters->exec('CREATE TABLE character_achievement (guid INTEGER, achievement INTEGER, date INTEGER)');
        $this->characters->exec('CREATE TABLE character_glyphs (guid INTEGER, talentGroup INTEGER, glyph1 INTEGER, glyph2 INTEGER, glyph3 INTEGER, glyph4 INTEGER, glyph5 INTEGER, glyph6 INTEGER)');
        $this->characters->exec(
            "INSERT INTO characters VALUES (2140, 8, 'Deleted', 1, 1, 0, 10, 0, 0, 0, 0, 0, 0, 0, 0, 1700000000)",
        );
        file_put_contents($this->dbcDir . '/SpellIcon_3.3.5_12340.csv', "ID,TextureFilename\n10,Interface\\Icons\\Ability_Rogue_SinisterStrike\n");
        file_put_contents($this->dbcDir . '/TalentTab_3.3.5_12340.csv', "ID,Name_lang[0],SpellIconID,ClassMask\n1,Assassination,10,8\n");
        file_put_contents($this->dbcDir . '/Talent_3.3.5_12340.csv', "ID,TabID,TierID,ColumnIndex,SpellRank[0],SpellRank[1],SpellRank[2],SpellRank[3],SpellRank[4],PrereqTalent[0],PrereqTalent[1],PrereqTalent[2],PrereqRank[0],PrereqRank[1],PrereqRank[2]\n11,1,1,2,100,101,102,0,0,0,0,0,0,0,0\n");
        file_put_contents($this->dbcDir . '/Spell_armory.csv', "ID,Name_lang[0],Description_lang[0],SpellIconID,EffectBasePoints[0],EffectBasePoints[1],EffectBasePoints[2],EffectDieSides[0],EffectDieSides[1],EffectDieSides[2]\n100,Sinister Strike,Deals damage.,10,10,0,0,5,0,0\n");
        file_put_contents($this->dbcDir . '/GlyphProperties_3.3.5_12340.csv', "ID,SpellID\n5000,100\n");
        file_put_contents($this->dbcDir . '/Achievement_3.3.5_12340.csv', "ID,Title_lang[0],Description_lang[0],Points,Category,IconID\n1,Test,Desc,10,92,10\n");
        file_put_contents($this->dbcDir . '/AchievementCategory_3.3.5_12340.csv', "ID,ParentID,Name_lang[0]\n92,-1,General\n");


        $this->settingsRepository = new AdminSettingsFakeSettingsRepository();
        $this->settings = new SiteSettingsService(
            $this->settingsRepository,
            new SettingsEncryption(static fn (): string => str_repeat('k', 32)),
        );
        $this->previousAppEnv = getenv('APP_ENV') === false ? null : (string) getenv('APP_ENV');
        putenv('APP_ENV=local');
    }

    protected function tearDown(): void
    {
        $previous = $this->previousAppEnv === null ? 'null' : $this->previousAppEnv;
        putenv('APP_ENV=' . $previous);
        $files = glob($this->dbcDir . '/*');
        array_map('unlink', $files === false ? [] : $files);
        rmdir($this->dbcDir);
    }

    private function handler(?ProfileSessionResolver $resolver = null, ?BotExclusionService $bots = null): ArmoryCharacterHandler
    {
        $dbc = new ArmoryDbc($this->dbcDir);
        $armory = new Armory($dbc, $this->characters, $this->world, 'Realm', '1', $this->characters, '/assets/armory', '/icons');
        $pages = new AuthPageRenderer(
            new CsrfService(static fn (): string => str_repeat('k', 32)),
            function (string $template, array $data): string {
                $this->rendered = ['template' => $template, 'data' => $data];

                return 'rendered';
            },
        );

        return new ArmoryCharacterHandler($armory, new PdoArmoryCharacterRepository($armory, $dbc), $dbc, $pages, $resolver, $this->settings, $bots);
    }

    public function testRendersTheCharacterPageWithEquipmentAndViewerPayload(): void
    {
        $this->settings->setPlain('armory.visibility', 'public');

        $response = $this->handler()->character(
            (new ServerRequestFactory())->createServerRequest('GET', '/armory/character/2139'),
            (new ResponseFactory())->createResponse(),
            2139,
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('armory/armory-character.twig', $this->rendered['template']);
        $data = $this->rendered['data'];
        self::assertSame('Hjuluihags', $data['name']);
        self::assertSame('Dwarf', $data['race']);
        self::assertSame('Rogue', $data['class']);
        self::assertSame('Yuru Camp', $data['guild']);
        self::assertSame(21, $data['guildId']);

        $item = $data['equipmentBySlot'][4] ?? null;
        self::assertIsArray($item);
        self::assertSame(1234, $item['itemEntry']);
        self::assertSame(3, $item['quality']);
        self::assertSame('inv_sword_01', $item['icon']);
        self::assertSame('Test Blade', $item['tooltip']['name']);
        self::assertSame(3789, $item['enchant']);

        self::assertSame(1234, $data['viewer']['appearance']['items'][0]['itemEntry'] ?? null);
        self::assertSame(21420, $data['stats']['maxhealth'] ?? null);
    }

    public function testSignedInVisibilityAsksForSignIn(): void
    {
        $this->settings->setPlain('armory.visibility', 'signed_in');

        $response = $this->handler()->character(
            (new ServerRequestFactory())->createServerRequest('GET', '/armory/character/2139'),
            (new ResponseFactory())->createResponse(),
            2139,
        );

        self::assertSame(401, $response->getStatusCode());
        self::assertNull($this->rendered['template']);
    }

    public function testSignedInUserCanViewAGatedCharacterPage(): void
    {
        $this->settings->setPlain('armory.visibility', 'signed_in');
        $now = new DateTimeImmutable('2026-12-16T12:00:00+00:00');
        $clock = static fn (): DateTimeImmutable => $now;
        $sessions = new SessionService(new InMemorySessionRepository(), $clock, new TokenService($clock));
        $http = new HttpSupport(new CsrfService(static fn (): string => str_repeat('k', 32)), $sessions, new ArmoryFakeTurnstile());
        $created = $sessions->create(42, 'password');
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/armory/character/2139')
            ->withCookieParams([SessionService::COOKIE_NAME => $created->rawToken]);

        $response = $this->handler(new ProfileSessionResolver($sessions, $http))->character(
            $request,
            (new ResponseFactory())->createResponse(),
            2139,
        );

        self::assertSame(200, $response->getStatusCode());
    }

    public function testBotExcludedCharacterAnswers404(): void
    {
        $this->settings->setPlain('armory.visibility', 'public');
        $repository = new ArmoryFakeBotExclusionRepository();
        $repository->excludedGuids = [2139];

        $response = $this->handler(null, new BotExclusionService($repository))->character(
            (new ServerRequestFactory())->createServerRequest('GET', '/armory/character/2139'),
            (new ResponseFactory())->createResponse(),
            2139,
        );

        self::assertSame(404, $response->getStatusCode());
    }

    public function testSoftDeletedCharacterAnswers404(): void
    {
        $this->settings->setPlain('armory.visibility', 'public');

        $response = $this->handler()->character(
            (new ServerRequestFactory())->createServerRequest('GET', '/armory/character/2140'),
            (new ResponseFactory())->createResponse(),
            2140,
        );

        self::assertSame(404, $response->getStatusCode());
    }

    public function testMissingStatsRowRendersWithoutStats(): void
    {
        $this->settings->setPlain('armory.visibility', 'public');
        $this->characters->exec('DELETE FROM character_stats');

        $response = $this->handler()->character(
            (new ServerRequestFactory())->createServerRequest('GET', '/armory/character/2139'),
            (new ResponseFactory())->createResponse(),
            2139,
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertNull($this->rendered['data']['stats'] ?? null);
    }

    public function testTalentsAndAchievementsRenderTheirTemplates(): void
    {
        $this->settings->setPlain('armory.visibility', 'public');
        $handler = $this->handler();

        $talents = $handler->talents(
            (new ServerRequestFactory())->createServerRequest('GET', '/armory/character/2139/talents'),
            (new ResponseFactory())->createResponse(),
            2139,
        );
        self::assertSame(200, $talents->getStatusCode());
        self::assertSame('armory/armory-talents.twig', $this->rendered['template']);

        $this->rendered = ['template' => null, 'data' => []];
        $achievements = $handler->achievements(
            (new ServerRequestFactory())->createServerRequest('GET', '/armory/character/2139/achievements'),
            (new ResponseFactory())->createResponse(),
            2139,
        );
        self::assertSame(200, $achievements->getStatusCode());
        self::assertStringContainsString('achievements', (string) $this->rendered['template']);
    }
}
