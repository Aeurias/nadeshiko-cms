<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tool;

use Closure;
use DateTimeImmutable;

/**
 * One fixed template per method, validated name/ids only,
 * audited outcome. No free-text path exists and none is coming:
 * the executor runs on a GM credential, so anything interpolated
 * here is a constant or SoapCommandValidator-approved. Audit
 * failures are swallowed - they must never mask the command
 * result or its exception.
 */
final class SoapGateway
{
    private readonly SoapToolDispatch $dispatch;

    /**
     * @param Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        SoapCommandExecutorInterface $executor,
        ToolAuditRepositoryInterface $audit,
        Closure $clock,
    ) {
        $this->dispatch = new SoapToolDispatch(
            new SoapToolRunner($executor, new SoapAuditRecorder($audit, $clock)),
        );
    }

    /**
     * `.unstuck $playername [inn/graveyard/startzone]`
     *
     * The location slot is omitted, so the player goes to
     * their hearth location.
     */
    public function unstuck(int $actorAccountId, string $characterName): string
    {
        return $this->dispatch->unstuck($actorAccountId, $characterName);
    }

    /**
     * `.send items #playername "#subject" "#text" itemid1[:count1] ...`
     *
     * Subject and text are fixed constants.
     */
    public function sendItems(int $actorAccountId, string $characterName, int $itemId, int $count): string
    {
        return $this->dispatch->sendItems($actorAccountId, $characterName, $itemId, $count);
    }

    /**
     * `.mail return $player $mailId`
     *
     * Returns the named mail to its original sender, with its
     * money and surviving attachments.
     */
    public function mailReturn(int $actorAccountId, string $characterName, int $mailId): string
    {
        return $this->dispatch->mailReturn($actorAccountId, $characterName, $mailId);
    }

    /**
     * `.item restore [#recoveryItemId] [#playername]`
     *
     * The first slot is the recovery-table row id, not the
     * item entry: `HandleItemRestoreCommand` looks the row up
     * by that id and checks it belongs to the named player.
     */
    public function itemRestore(int $actorAccountId, string $characterName, int $restoreId): string
    {
        return $this->dispatch->itemRestore($actorAccountId, $characterName, $restoreId);
    }

    /**
     * `.pdump write $filename $playerNameOrGUID`
     *
     * The filename slot is derived from the validated character
     * name: a bare lowercase name with a .sql suffix, written
     * under the worldserver working directory. The dump lands on
     * the worldserver filesystem; nothing here reads it back, so
     * the reply is the audit evidence only.
     */
    public function characterDump(int $actorAccountId, string $characterName): string
    {
        return $this->dispatch->characterDump($actorAccountId, $characterName);
    }

    /**
     * `.pdump load $filename $account [$characterName] [#characterGUID]`
     *
     * Slot 2 is the destination ACCOUNT, never the character name.
     * Name is optional upstream (keeps dump name when omitted).
     * Callers pass the current owner's account - yes, that makes
     * "transfer" a restore-in-place. See CharacterDumpTool.
     */
    public function pdumpLoad(
        int $actorAccountId,
        string $fileName,
        int $targetAccountId,
        string $characterName,
    ): string {
        return $this->dispatch->pdumpLoad($actorAccountId, $fileName, $targetAccountId, $characterName);
    }

    /**
     * `.character rename $player`
     *
     * No new name is supplied: the handler sets the at-login
     * rename flag and the player chooses the new name on the
     * character selection screen at next login.
     */
    public function renameCharacter(int $actorAccountId, string $characterName): string
    {
        return $this->dispatch->renameCharacter($actorAccountId, $characterName);
    }

    /**
     * `.character customize $player`
     *
     * Sets the at-login customize flag; appearance choices are
     * made on the character selection screen at next login.
     * The command spelling is the upstream American one even
     * though the audit key and the site copy use 'customise'.
     */
    public function customiseCharacter(int $actorAccountId, string $characterName): string
    {
        return $this->dispatch->customiseCharacter($actorAccountId, $characterName);
    }

    /**
     * `.character changefaction $player`
     *
     * The pinned handler accepts only the player identifier:
     * there is no target race argument, because the at-login
     * faction-change flow lets the player pick a race of the
     * opposite faction. A separate `.character changerace`
     * command exists upstream for a same-faction race change;
     * it is not used here.
     */
    public function factionChange(int $actorAccountId, string $characterName): string
    {
        return $this->dispatch->factionChange($actorAccountId, $characterName);
    }

    /**
     * `.character deleted list $name`
     *
     * Read-only ownership check before restore, deliberately
     * unaudited (the restore is the audited act). Needle is a
     * LIKE fragment upstream - parse the reply and check EXACT
     * name + account id yourself. Trusting the fragment is how
     * some melt restores a stranger's corpse.
     */
    public function deletedList(int $actorAccountId, string $characterName): string
    {
        return $this->dispatch->deletedList($actorAccountId, $characterName);
    }

    /**
     * `.character deleted restore #guid`
     *
     * Guid needle ONLY, parsed from the deleted-list reply.
     * A name fragment restores every matching corpse including
     * other accounts'. Proper mess. Name is audit decoration;
     * guid is the reference.
     */
    public function deletedRestore(int $actorAccountId, string $characterName, int $characterGuid): string
    {
        return $this->dispatch->deletedRestore($actorAccountId, $characterName, $characterGuid);
    }
}
