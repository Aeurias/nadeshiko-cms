<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Tool;

use App\Tool\ToolAuditRecord;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ToolAuditRecordTest extends TestCase
{
    public function testNullableStringsAreTrimmedAndEmptyBecomesNull(): void
    {
        $record = $this->record(characterName: '  Testname  ', errorClass: '   ');

        self::assertSame('Testname', $record->characterName);
        self::assertNull($record->errorClass);
    }

    public function testInvalidUtf8CharacterNameBecomesNull(): void
    {
        $record = $this->record(characterName: "bad\xFF\xFE name");

        self::assertNull($record->characterName);
    }

    public function testCharacterNameTruncatesByCodePoints(): void
    {
        $record = $this->record(characterName: str_repeat('é', 20));

        self::assertSame(12, mb_strlen((string) $record->characterName, 'UTF-8'));
        self::assertTrue(mb_check_encoding((string) $record->characterName, 'UTF-8'));
    }

    public function testErrorClassTruncatesByCodePoints(): void
    {
        $record = $this->record(errorClass: str_repeat('a', 80));

        self::assertSame(64, mb_strlen((string) $record->errorClass, 'UTF-8'));
    }

    public function testToolIsTrimmedCappedAndMustNotBeEmpty(): void
    {
        $record = $this->record(tool: '  ' . str_repeat('t', 40) . '  ');

        self::assertSame(str_repeat('t', 32), $record->tool);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Tool audit tool must not be empty or invalid.');

        $this->record(tool: '   ');
    }

    public function testInvalidUtf8ToolIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Tool audit tool must not be empty or invalid.');

        $this->record(tool: "bad\xFFtool");
    }

    public function testIdsMustBePositive(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Tool audit id must be positive.');

        new ToolAuditRecord(
            id: 0,
            actorAccountId: 42,
            tool: 'character.unstuck',
            characterName: 'Testname',
            itemId: null,
            success: true,
            errorClass: null,
            createdAt: new DateTimeImmutable('now'),
        );
    }

    public function testActorAndItemIdsAreGuarded(): void
    {
        try {
            new ToolAuditRecord(
                id: 1,
                actorAccountId: 0,
                tool: 'character.unstuck',
                characterName: 'Testname',
                itemId: null,
                success: true,
                errorClass: null,
                createdAt: new DateTimeImmutable('now'),
            );
            self::fail('Expected InvalidArgumentException for actor id.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Tool audit actor account id must be positive.', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Tool audit item id must be positive when set.');

        new ToolAuditRecord(
            id: 1,
            actorAccountId: 42,
            tool: 'send.items',
            characterName: 'Testname',
            itemId: 0,
            success: true,
            errorClass: null,
            createdAt: new DateTimeImmutable('now'),
        );
    }

    private function record(
        string $tool = 'character.unstuck',
        ?string $characterName = 'Testname',
        ?string $errorClass = null,
    ): ToolAuditRecord {
        return new ToolAuditRecord(
            id: 1,
            actorAccountId: 42,
            tool: $tool,
            characterName: $characterName,
            itemId: null,
            success: true,
            errorClass: $errorClass,
            createdAt: new DateTimeImmutable('2026-12-16 12:00:00'),
        );
    }
}
