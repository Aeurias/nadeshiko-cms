<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Tool;

use App\Tool\SoapGateway;
use App\Tool\ToolCommandException;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Command strings are the verified AzerothCore forms at
 * commit 092e9ba6ff8dc6d861dddd1f31baa9d404381a85:
 * `.unstuck $playername`, `.send items #playername "#subject"
 * "#text" itemid[:count]`, `.mail return $player $mailId`,
 * `.item restore [#recoveryItemId] [#playername]` and
 * `.pdump write $filename $playerNameOrGUID`.
 */
final class SoapGatewayTest extends TestCase
{
    private FakeExecutor $executor;
    private FakeAuditRepository $audit;
    private SoapGateway $gateway;
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->executor = new FakeExecutor();
        $this->audit = new FakeAuditRepository();
        $this->now = new DateTimeImmutable('2026-12-16 12:00:00', new DateTimeZone('UTC'));
        $now = $this->now;
        $this->gateway = new SoapGateway(
            $this->executor,
            $this->audit,
            static fn (): DateTimeImmutable => $now,
        );
    }

    public function testUnstuckBuildsVerifiedCommandAndAuditsSuccess(): void
    {
        $reply = $this->gateway->unstuck(42, 'Testname');

        self::assertSame('stub reply', $reply);
        self::assertSame(['.unstuck Testname'], $this->executor->commands);
        self::assertCount(1, $this->audit->records);
        $record = $this->audit->records[0];
        self::assertSame(42, $record->actorAccountId);
        self::assertSame('character.unstuck', $record->tool);
        self::assertSame('Testname', $record->characterName);
        self::assertNull($record->itemId);
        self::assertTrue($record->success);
        self::assertNull($record->errorClass);
        self::assertSame($this->now, $record->createdAt);
    }

    public function testSendItemsBuildsVerifiedCommandWithFixedWording(): void
    {
        $this->gateway->sendItems(42, 'Testname', 1234, 2);

        self::assertSame(
            ['.send items Testname "Returned item" "An item was returned to you." 1234:2'],
            $this->executor->commands,
        );
        $record = $this->audit->records[0];
        self::assertSame('send.items', $record->tool);
        self::assertSame(1234, $record->itemId);
        self::assertTrue($record->success);
    }

    public function testMailReturnBuildsVerifiedCommand(): void
    {
        $this->gateway->mailReturn(42, 'Testname', 99);

        self::assertSame(['.mail return Testname 99'], $this->executor->commands);
        $record = $this->audit->records[0];
        self::assertSame('mail.return', $record->tool);
        self::assertSame(99, $record->itemId);
    }

    public function testItemRestoreBuildsVerifiedCommandRestoreIdFirst(): void
    {
        $this->gateway->itemRestore(42, 'Testname', 7);

        self::assertSame(['.item restore 7 Testname'], $this->executor->commands);
        $record = $this->audit->records[0];
        self::assertSame('item.restore', $record->tool);
        self::assertSame(7, $record->itemId);
    }

    public function testCharacterDumpBuildsVerifiedCommandWithDerivedFileName(): void
    {
        $this->gateway->characterDump(42, 'Testname');

        self::assertSame(['.pdump write testname.sql Testname'], $this->executor->commands);
        $record = $this->audit->records[0];
        self::assertSame('character.pdump', $record->tool);
        self::assertNull($record->itemId);
    }

    public function testRenameCharacterBuildsVerifiedCommandAndAuditsSuccess(): void
    {
        $reply = $this->gateway->renameCharacter(42, 'Testname');

        self::assertSame('stub reply', $reply);
        self::assertSame(['.character rename Testname'], $this->executor->commands);
        $record = $this->audit->records[0];
        self::assertSame('character.rename', $record->tool);
        self::assertSame('Testname', $record->characterName);
        self::assertNull($record->itemId);
        self::assertTrue($record->success);
    }

    public function testCustomiseCharacterBuildsVerifiedCommandWithUpstreamSpelling(): void
    {
        $this->gateway->customiseCharacter(42, 'Testname');

        self::assertSame(['.character customize Testname'], $this->executor->commands);
        $record = $this->audit->records[0];
        self::assertSame('character.customise', $record->tool);
        self::assertNull($record->itemId);
    }

    public function testFactionChangeBuildsVerifiedCommandWithNoRaceArgument(): void
    {
        $this->gateway->factionChange(42, 'Testname');

        self::assertSame(['.character changefaction Testname'], $this->executor->commands);
        $record = $this->audit->records[0];
        self::assertSame('character.factionchange', $record->tool);
        self::assertNull($record->itemId);
    }

    public function testDeletedListBuildsVerifiedCommandWithoutAuditing(): void
    {
        $reply = $this->gateway->deletedList(42, 'Testname');

        self::assertSame('stub reply', $reply);
        self::assertSame(['.character deleted list Testname'], $this->executor->commands);
        self::assertSame([], $this->audit->records);
    }

    public function testDeletedRestoreBuildsVerifiedCommandByGuidAndAuditsWithGuidReference(): void
    {
        $this->gateway->deletedRestore(42, 'Testname', 77);

        self::assertSame(['.character deleted restore 77'], $this->executor->commands);
        $record = $this->audit->records[0];
        self::assertSame('character.deleted_restore', $record->tool);
        self::assertSame('Testname', $record->characterName);
        self::assertSame(77, $record->itemId);
        self::assertTrue($record->success);
    }

    public function testDeletedRestoreGuidMustBePositive(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Character guid must be positive.');

        try {
            $this->gateway->deletedRestore(42, 'Testname', 0);
        } finally {
            self::assertSame([], $this->executor->commands);
            self::assertSame([], $this->audit->records);
        }
    }

    public function testDeletedListRejectsInvalidNameBeforeExecution(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Character name is invalid.');

        try {
            $this->gateway->deletedList(42, 'Bad Name!');
        } finally {
            self::assertSame([], $this->executor->commands);
        }
    }

    public function testCommandFailureAuditsFailureAndRethrowsScrubbedException(): void
    {
        $this->executor->toThrow = new ToolCommandException('SOAP command failed.');

        try {
            $this->gateway->unstuck(42, 'Testname');
            self::fail('Expected ToolCommandException.');
        } catch (ToolCommandException $exception) {
            self::assertSame('SOAP command failed.', $exception->getMessage());
            self::assertStringNotContainsString('unstuck', $exception->getMessage());
            self::assertStringNotContainsString('Testname', $exception->getMessage());
        }

        self::assertCount(1, $this->audit->records);
        $record = $this->audit->records[0];
        self::assertFalse($record->success);
        self::assertSame(ToolCommandException::class, $record->errorClass);
        self::assertSame('character.unstuck', $record->tool);
    }

    public function testAuditFailureNeverMasksCommandSuccess(): void
    {
        $this->audit->throwOnRecord = true;

        $reply = $this->gateway->unstuck(42, 'Testname');

        self::assertSame('stub reply', $reply);
        self::assertSame(['.unstuck Testname'], $this->executor->commands);
    }

    public function testAuditFailureNeverMasksCommandFailure(): void
    {
        $this->audit->throwOnRecord = true;
        $this->executor->toThrow = new ToolCommandException('SOAP command failed.');

        $this->expectException(ToolCommandException::class);
        $this->expectExceptionMessageIs('SOAP command failed.');

        $this->gateway->unstuck(42, 'Testname');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidCharacterNames(): array
    {
        return [
            'semicolon injection' => ['Test;server info'],
            'space injection' => ['Test Name'],
            'newline injection' => ["Test\nserver info"],
            'carriage return injection' => ["Test\rserver info"],
            'unicode letter trick' => ['Téstname'],
            'fullwidth trick' => ['Ｔestname'],
            'digit in name' => ['Test1'],
            'quote breakout' => ['Test"name'],
            'leading dot' => ['.Testname'],
            'empty' => [''],
            'one letter' => ['A'],
            'thirteen letters' => ['Abcdefghijklm'],
        ];
    }

    #[DataProvider('invalidCharacterNames')]
    public function testInvalidCharacterNamesAreRejectedBeforeExecution(string $name): void
    {
        try {
            $this->gateway->unstuck(42, $name);
            self::fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Character name is invalid.', $exception->getMessage());
            if ($name !== '') {
                self::assertStringNotContainsString($name, $exception->getMessage());
            }
        }

        self::assertSame([], $this->executor->commands);
        self::assertSame([], $this->audit->records);
    }

    public function testTwoAndTwelveLetterNamesAreAccepted(): void
    {
        $this->gateway->unstuck(42, 'Ab');
        $this->gateway->unstuck(42, 'Abcdefghijkl');

        self::assertSame(['.unstuck Ab', '.unstuck Abcdefghijkl'], $this->executor->commands);
    }

    public function testActorAccountIdMustBePositive(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Actor account id must be positive.');

        try {
            $this->gateway->unstuck(0, 'Testname');
        } finally {
            self::assertSame([], $this->executor->commands);
            self::assertSame([], $this->audit->records);
        }
    }

    public function testItemIdMustBePositive(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Item id must be positive.');

        $this->gateway->sendItems(42, 'Testname', 0, 1);
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function invalidItemCounts(): array
    {
        return [
            'zero' => [0],
            'negative' => [-1],
            'above maximum' => [1001],
        ];
    }

    #[DataProvider('invalidItemCounts')]
    public function testItemCountBoundsAreEnforced(int $count): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Item count must be between 1 and 1000.');

        $this->gateway->sendItems(42, 'Testname', 1234, $count);
    }

    public function testItemCountBoundariesAreAccepted(): void
    {
        $this->gateway->sendItems(42, 'Testname', 1234, 1);
        $this->gateway->sendItems(42, 'Testname', 1234, 1000);

        self::assertSame(
            [
                '.send items Testname "Returned item" "An item was returned to you." 1234:1',
                '.send items Testname "Returned item" "An item was returned to you." 1234:1000',
            ],
            $this->executor->commands,
        );
    }

    public function testMailAndRestoreIdsMustBePositive(): void
    {
        try {
            $this->gateway->mailReturn(42, 'Testname', 0);
            self::fail('Expected InvalidArgumentException for mail id.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Mail id must be positive.', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Restore id must be positive.');

        $this->gateway->itemRestore(42, 'Testname', 0);
    }
}
