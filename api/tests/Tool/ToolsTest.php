<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Tool;

use App\Characters\CharacterRecord;
use App\Tool\CharacterDumpTool;
use App\Tool\CustomiseTool;
use App\Tool\DeletedRestoreTool;
use App\Tool\ItemRestoreTool;
use App\Tool\MailReturnTool;
use App\Tool\RaceChangeTool;
use App\Tool\RenameTool;
use App\Tool\SoapCommandTemplates;
use App\Tool\SoapGateway;
use App\Tool\ToolAccessException;
use App\Tool\UnstuckTool;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ToolsTest extends TestCase
{
    private FakeExecutor $executor;
    private FakeAuditRepository $audit;
    private FakeCharacterRepository $characters;
    private SoapGateway $gateway;

    protected function setUp(): void
    {
        $this->executor = new FakeExecutor();
        $this->audit = new FakeAuditRepository();
        $this->characters = new FakeCharacterRepository();
        $this->characters->add($this->character(guid: 11, accountId: 42, name: 'Testname'));
        $this->characters->add($this->character(guid: 12, accountId: 99, name: 'Othername'));
        $now = new DateTimeImmutable('2026-12-16 12:00:00', new DateTimeZone('UTC'));
        $this->gateway = new SoapGateway(
            $this->executor,
            $this->audit,
            static fn (): DateTimeImmutable => $now,
        );
    }

    public function testUnstuckToolRunsForOwnedCharacter(): void
    {
        $tool = new UnstuckTool($this->characters, $this->gateway);

        $reply = $tool->unstuck(42, 'Testname');

        self::assertSame('stub reply', $reply);
        self::assertSame(['.unstuck Testname'], $this->executor->commands);
        self::assertCount(1, $this->audit->records);
    }

    public function testToolsUseStoredNameNotCallerSpelling(): void
    {
        $tool = new UnstuckTool($this->characters, $this->gateway);

        $tool->unstuck(42, 'testname');

        self::assertSame(['.unstuck Testname'], $this->executor->commands);
    }

    public function testMailReturnToolRunsForOwnedCharacter(): void
    {
        $tool = new MailReturnTool($this->characters, $this->gateway);

        $tool->returnMail(42, 'Testname', 99);

        self::assertSame(['.mail return Testname 99'], $this->executor->commands);
    }

    public function testItemRestoreToolRunsForOwnedCharacter(): void
    {
        $tool = new ItemRestoreTool($this->characters, $this->gateway);

        $tool->restore(42, 'Testname', 7);

        self::assertSame(['.item restore 7 Testname'], $this->executor->commands);
    }

    public function testCharacterDumpToolRunsForOwnedCharacter(): void
    {
        $tool = new CharacterDumpTool($this->characters, $this->gateway);

        $tool->dump(42, 'Testname');

        self::assertSame(['.pdump write testname.sql Testname'], $this->executor->commands);
    }

    public function testPdumpLoadTemplateTakesTheAccountBeforeTheOptionalName(): void
    {
        self::assertSame(
            '.pdump load testname.sql 42 Testname',
            SoapCommandTemplates::pdumpLoad('testname.sql', 42, 'Testname'),
        );
        self::assertSame(
            '.pdump load testname.sql 42',
            SoapCommandTemplates::pdumpLoad('testname.sql', 42),
        );
    }

    public function testPdumpLoadUsesTheCharactersAccountAndStoredName(): void
    {
        $tool = new CharacterDumpTool($this->characters, $this->gateway);

        $tool->load(99, 'testname.sql', 'testname');

        self::assertSame(['.pdump load testname.sql 42 Testname'], $this->executor->commands);
    }

    public function testPdumpLoadRefusesAnUnknownCharacterBeforeAnyCommand(): void
    {
        $tool = new CharacterDumpTool($this->characters, $this->gateway);

        $message = $this->refusalMessage(fn (): string => $tool->load(99, 'missingname.sql', 'Missingname'));

        self::assertSame('Character not found.', $message);
        self::assertSame([], $this->executor->commands);
        self::assertSame([], $this->audit->records);
    }

    public function testRenameToolRunsForOwnedCharacter(): void
    {
        $tool = new RenameTool($this->characters, $this->gateway);

        $tool->rename(42, 'testname');

        self::assertSame(['.character rename Testname'], $this->executor->commands);
        self::assertCount(1, $this->audit->records);
        self::assertSame('character.rename', $this->audit->records[0]->tool);
    }

    public function testCustomiseToolRunsForOwnedCharacter(): void
    {
        $tool = new CustomiseTool($this->characters, $this->gateway);

        $tool->customise(42, 'Testname');

        self::assertSame(['.character customize Testname'], $this->executor->commands);
        self::assertSame('character.customise', $this->audit->records[0]->tool);
    }

    public function testRaceChangeToolRunsFactionChangeForAllianceAndHordeCharacters(): void
    {
        $this->characters->add($this->character(guid: 14, accountId: 42, name: 'Hordename', raceId: 2));
        $tool = new RaceChangeTool($this->characters, $this->gateway);

        $tool->changeRace(42, 'Testname');
        $tool->changeRace(42, 'hordename');

        self::assertSame(
            ['.character changefaction Testname', '.character changefaction Hordename'],
            $this->executor->commands,
        );
        self::assertSame('character.factionchange', $this->audit->records[0]->tool);
    }

    public function testRaceChangeToolRejectsCharacterWithUnknownRace(): void
    {
        $this->characters->add($this->character(guid: 15, accountId: 42, name: 'Oddname', raceId: 9));
        $tool = new RaceChangeTool($this->characters, $this->gateway);

        try {
            $tool->changeRace(42, 'Oddname');
            self::fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Invalid character.', $exception->getMessage());
        }

        self::assertSame([], $this->executor->commands);
        self::assertSame([], $this->audit->records);
    }

    public function testDeletedRestoreToolRestoresOwnDeletedCharacterByParsedGuid(): void
    {
        $this->executor->reply = "GUID: 77 Name: Deletedname Level: 80 Account: TESTER (42) Date: 2026-01-06 22:10:50\n"
            . "GUID: 78 Name: Otherdel Level: 10 Account: OTHER (99) Date: 2026-01-05 22:10:50\n";
        $tool = new DeletedRestoreTool($this->gateway);

        $tool->restore(42, 'deletedname');

        self::assertSame(
            ['.character deleted list deletedname', '.character deleted restore 77'],
            $this->executor->commands,
        );
        self::assertCount(1, $this->audit->records);
        $record = $this->audit->records[0];
        self::assertSame('character.deleted_restore', $record->tool);
        self::assertSame('Deletedname', $record->characterName);
        self::assertSame(77, $record->itemId);
    }

    public function testDeletedRestoreToolAcceptsChatFormatLines(): void
    {
        $this->executor->reply = '| 77 | Deletedname | 80 | TESTER (42) | 2026-01-06 22:10:50 |';
        $tool = new DeletedRestoreTool($this->gateway);

        $tool->restore(42, 'Deletedname');

        self::assertSame(
            ['.character deleted list Deletedname', '.character deleted restore 77'],
            $this->executor->commands,
        );
    }

    public function testDeletedRestoreToolPicksFirstOwnMatchWhenNameWasDeletedTwice(): void
    {
        $this->executor->reply = "GUID: 79 Name: Deletedname Level: 81 Account: TESTER (42) Date: 2026-02-06 22:10:50\n"
            . "GUID: 77 Name: Deletedname Level: 80 Account: TESTER (42) Date: 2026-01-06 22:10:50\n";
        $tool = new DeletedRestoreTool($this->gateway);

        $tool->restore(42, 'Deletedname');

        self::assertSame('.character deleted restore 79', $this->executor->commands[1] ?? null);
    }

    public function testDeletedRestoreToolRefusesForeignAndMissingIdentically(): void
    {
        $tool = new DeletedRestoreTool($this->gateway);

        $this->executor->reply = "GUID: 77 Name: Otherdel Level: 80 Account: OTHER (99) Date: 2026-01-06 22:10:50\n";
        $foreign = $this->refusalMessage(fn (): string => $tool->restore(42, 'Otherdel'));
        self::assertSame(['.character deleted list Otherdel'], $this->executor->commands);

        $this->executor->commands = [];
        $this->executor->reply = 'stub reply';
        $missing = $this->refusalMessage(fn (): string => $tool->restore(42, 'Missingname'));

        self::assertSame('Character not found for this account.', $foreign);
        self::assertSame($foreign, $missing);
        self::assertSame(['.character deleted list Missingname'], $this->executor->commands);
        self::assertSame([], $this->audit->records);
    }

    public function testDeletedRestoreToolRefusesSubstringNameMatches(): void
    {
        $this->executor->reply = "GUID: 77 Name: Deletedname Level: 80 Account: TESTER (42) Date: 2026-01-06 22:10:50\n";
        $tool = new DeletedRestoreTool($this->gateway);

        $message = $this->refusalMessage(fn (): string => $tool->restore(42, 'Deleted'));

        self::assertSame('Character not found for this account.', $message);
        self::assertSame(['.character deleted list Deleted'], $this->executor->commands);
        self::assertSame([], $this->audit->records);
    }

    public function testDeletedRestoreToolRejectsInvalidNameBeforeAnyCommand(): void
    {
        $tool = new DeletedRestoreTool($this->gateway);

        try {
            $tool->restore(42, 'Bad Name!');
            self::fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Character name is invalid.', $exception->getMessage());
        }

        self::assertSame([], $this->executor->commands);
    }

    public function testMissingAndForeignCharactersGetIdenticalGenericRefusal(): void
    {
        $tool = new UnstuckTool($this->characters, $this->gateway);

        $missing = $this->refusalMessage(fn (): string => $tool->unstuck(42, 'Missingname'));
        $foreign = $this->refusalMessage(fn (): string => $tool->unstuck(42, 'Othername'));

        self::assertSame('Character not found for this account.', $missing);
        self::assertSame($missing, $foreign);
        self::assertSame([], $this->executor->commands);
        self::assertSame([], $this->audit->records);
    }

    public function testEveryToolRefusesForeignCharactersGenerically(): void
    {
        $unstuck = new UnstuckTool($this->characters, $this->gateway);
        $mailReturn = new MailReturnTool($this->characters, $this->gateway);
        $itemRestore = new ItemRestoreTool($this->characters, $this->gateway);
        $dump = new CharacterDumpTool($this->characters, $this->gateway);
        $rename = new RenameTool($this->characters, $this->gateway);
        $customise = new CustomiseTool($this->characters, $this->gateway);
        $raceChange = new RaceChangeTool($this->characters, $this->gateway);

        $messages = [
            $this->refusalMessage(fn (): string => $unstuck->unstuck(42, 'Othername')),
            $this->refusalMessage(fn (): string => $mailReturn->returnMail(42, 'Missingname', 99)),
            $this->refusalMessage(fn (): string => $itemRestore->restore(42, 'Othername', 7)),
            $this->refusalMessage(fn (): string => $dump->dump(42, 'Missingname')),
            $this->refusalMessage(fn (): string => $rename->rename(42, 'Othername')),
            $this->refusalMessage(fn (): string => $customise->customise(42, 'Missingname')),
            $this->refusalMessage(fn (): string => $raceChange->changeRace(42, 'Othername')),
        ];

        self::assertSame(
            [
                'Character not found for this account.',
                'Character not found for this account.',
                'Character not found for this account.',
                'Character not found for this account.',
                'Character not found for this account.',
                'Character not found for this account.',
                'Character not found for this account.',
            ],
            $messages,
        );
        self::assertSame([], $this->executor->commands);
        self::assertSame([], $this->audit->records);
    }

    /**
     * @param callable(): string $run
     */
    private function refusalMessage(callable $run): string
    {
        try {
            $run();
        } catch (ToolAccessException $exception) {
            return $exception->getMessage();
        }

        self::fail('Expected ToolAccessException.');
    }

    private function character(int $guid, int $accountId, string $name, int $raceId = 1): CharacterRecord
    {
        return new CharacterRecord(
            guid: $guid,
            accountId: $accountId,
            name: $name,
            level: 80,
            classId: 1,
            raceId: $raceId,
            gender: 0,
            guildId: null,
            online: false,
            totalTimeSeconds: 3600,
        );
    }
}
