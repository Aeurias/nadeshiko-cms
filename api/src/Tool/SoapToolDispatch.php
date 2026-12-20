<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tool;

/**
 * Runs one validated SOAP tool command and audits its outcome.
 *
 * Every method builds exactly one fixed command template from a
 * validated character name and integer ids. There is no free-text
 * command method: the executor runs on a gmlevel credential, so
 * everything interpolated here is either a server-side constant or
 * a value that passed SoapCommandValidator.
 */
final class SoapToolDispatch
{
    private const string TOOL_UNSTUCK = 'character.unstuck';
    private const string TOOL_SEND_ITEMS = 'send.items';
    private const string TOOL_MAIL_RETURN = 'mail.return';
    private const string TOOL_ITEM_RESTORE = 'item.restore';
    private const string TOOL_CHARACTER_DUMP = 'character.pdump';
    private const string TOOL_CHARACTER_PDUMP_LOAD = 'character.pdump_load';
    private const string TOOL_CHARACTER_RENAME = 'character.rename';
    private const string TOOL_CHARACTER_CUSTOMISE = 'character.customise';
    private const string TOOL_CHARACTER_FACTIONCHANGE = 'character.factionchange';
    private const string TOOL_CHARACTER_DELETED_RESTORE = 'character.deleted_restore';

    public function __construct(
        private readonly SoapToolRunner $runner,
    ) {
    }

    public function unstuck(int $actorAccountId, string $characterName): string
    {
        SoapCommandValidator::actorAccountId($actorAccountId);
        SoapCommandValidator::characterName($characterName);

        return $this->runner->run(
            $actorAccountId,
            self::TOOL_UNSTUCK,
            $characterName,
            null,
            SoapCommandTemplates::unstuck($characterName),
        );
    }

    public function sendItems(int $actorAccountId, string $characterName, int $itemId, int $count): string
    {
        SoapCommandValidator::actorAccountId($actorAccountId);
        SoapCommandValidator::characterName($characterName);
        SoapCommandValidator::itemId($itemId);
        SoapCommandValidator::itemCount($count);

        return $this->runner->run(
            $actorAccountId,
            self::TOOL_SEND_ITEMS,
            $characterName,
            $itemId,
            SoapCommandTemplates::sendItems($characterName, $itemId, $count),
        );
    }

    public function mailReturn(int $actorAccountId, string $characterName, int $mailId): string
    {
        SoapCommandValidator::actorAccountId($actorAccountId);
        SoapCommandValidator::characterName($characterName);
        SoapCommandValidator::mailId($mailId);

        return $this->runner->run(
            $actorAccountId,
            self::TOOL_MAIL_RETURN,
            $characterName,
            $mailId,
            SoapCommandTemplates::mailReturn($characterName, $mailId),
        );
    }

    public function itemRestore(int $actorAccountId, string $characterName, int $restoreId): string
    {
        SoapCommandValidator::actorAccountId($actorAccountId);
        SoapCommandValidator::characterName($characterName);
        SoapCommandValidator::restoreId($restoreId);

        return $this->runner->run(
            $actorAccountId,
            self::TOOL_ITEM_RESTORE,
            $characterName,
            $restoreId,
            SoapCommandTemplates::itemRestore($restoreId, $characterName),
        );
    }

    public function characterDump(int $actorAccountId, string $characterName): string
    {
        SoapCommandValidator::actorAccountId($actorAccountId);
        SoapCommandValidator::characterName($characterName);

        return $this->runner->run(
            $actorAccountId,
            self::TOOL_CHARACTER_DUMP,
            $characterName,
            null,
            SoapCommandTemplates::characterDump($characterName),
        );
    }

    public function pdumpLoad(
        int $actorAccountId,
        string $fileName,
        int $targetAccountId,
        string $characterName,
    ): string {
        SoapCommandValidator::actorAccountId($actorAccountId);
        SoapCommandValidator::actorAccountId($targetAccountId);
        SoapCommandValidator::characterName($characterName);
        SoapCommandValidator::dumpFileName($fileName);

        return $this->runner->run(
            $actorAccountId,
            self::TOOL_CHARACTER_PDUMP_LOAD,
            $characterName,
            null,
            SoapCommandTemplates::pdumpLoad($fileName, $targetAccountId, $characterName),
        );
    }

    public function renameCharacter(int $actorAccountId, string $characterName): string
    {
        SoapCommandValidator::actorAccountId($actorAccountId);
        SoapCommandValidator::characterName($characterName);

        return $this->runner->run(
            $actorAccountId,
            self::TOOL_CHARACTER_RENAME,
            $characterName,
            null,
            SoapCommandTemplates::renameCharacter($characterName),
        );
    }

    public function customiseCharacter(int $actorAccountId, string $characterName): string
    {
        SoapCommandValidator::actorAccountId($actorAccountId);
        SoapCommandValidator::characterName($characterName);

        return $this->runner->run(
            $actorAccountId,
            self::TOOL_CHARACTER_CUSTOMISE,
            $characterName,
            null,
            SoapCommandTemplates::customiseCharacter($characterName),
        );
    }

    public function factionChange(int $actorAccountId, string $characterName): string
    {
        SoapCommandValidator::actorAccountId($actorAccountId);
        SoapCommandValidator::characterName($characterName);

        return $this->runner->run(
            $actorAccountId,
            self::TOOL_CHARACTER_FACTIONCHANGE,
            $characterName,
            null,
            SoapCommandTemplates::factionChange($characterName),
        );
    }

    public function deletedList(int $actorAccountId, string $characterName): string
    {
        SoapCommandValidator::actorAccountId($actorAccountId);
        SoapCommandValidator::characterName($characterName);

        return $this->runner->execute(SoapCommandTemplates::deletedList($characterName));
    }

    public function deletedRestore(int $actorAccountId, string $characterName, int $characterGuid): string
    {
        SoapCommandValidator::actorAccountId($actorAccountId);
        SoapCommandValidator::characterName($characterName);
        SoapCommandValidator::characterGuid($characterGuid);

        return $this->runner->run(
            $actorAccountId,
            self::TOOL_CHARACTER_DELETED_RESTORE,
            $characterName,
            $characterGuid,
            SoapCommandTemplates::deletedRestore($characterGuid),
        );
    }
}
