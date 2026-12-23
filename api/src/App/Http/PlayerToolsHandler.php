<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Characters\BotExclusionService;
use App\Characters\CharacterRecord;
use App\Characters\CharacterRepositoryInterface;
use App\Characters\MailboxMail;
use App\Characters\MailboxRepositoryInterface;
use App\Characters\RecoveryItem;
use App\Session\SessionRecord;
use App\Settings\SiteSettingsService;
use App\Tool\CharacterDumpTool;
use App\Tool\CustomiseTool;
use App\Tool\DeletedRestoreTool;
use App\Tool\ItemRestoreTool;
use App\Tool\MailReturnTool;
use App\Tool\RaceChangeTool;
use App\Tool\RenameTool;
use App\Tool\ToolAuditRepositoryInterface;
use App\Tool\UnstuckTool;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Player tools: the tools page and one gated tool call per action. */
final class PlayerToolsHandler
{
    private readonly PlayerToolActions $actions;

    public function __construct(
        private readonly ProfileSessionResolver $resolver,
        private readonly HttpSupport $http,
        private readonly CharacterRepositoryInterface $characters,
        UnstuckTool $unstuck,
        MailReturnTool $mailReturn,
        ItemRestoreTool $itemRestore,
        CharacterDumpTool $dump,
        private readonly AuthPageRenderer $pages,
        private readonly ?BotExclusionService $bots = null,
        ?RenameTool $rename = null,
        ?CustomiseTool $customise = null,
        ?RaceChangeTool $raceChange = null,
        ?DeletedRestoreTool $deletedRestore = null,
        private readonly ?ToolAuditRepositoryInterface $audit = null,
        ?SiteSettingsService $settings = null,
        private readonly ?MailboxRepositoryInterface $mailbox = null,
    ) {
        $this->actions = new PlayerToolActions(
            $resolver,
            $http,
            $unstuck,
            $mailReturn,
            $itemRestore,
            $dump,
            $settings,
            $rename,
            $customise,
            $raceChange,
            $deletedRestore,
        );
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->renderToolsPage($request, $response, false);
    }

    public function history(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->renderToolsPage($request, $response, true);
    }

    private function renderToolsPage(
        ServerRequestInterface $request,
        ResponseInterface $response,
        bool $withHistory,
    ): ResponseInterface {
        $current = $this->resolver->resolve($request);
        if ($current === null) {
            return $this->authenticationRequired($response);
        }

        $history = $withHistory && $this->audit !== null ? array_map(
            static fn ($record): array => [
                'tool' => $record->tool, 'character_name' => $record->characterName, 'item_id' => $record->itemId,
                'success' => $record->success, 'error_class' => $record->errorClass,
                'created_at' => $record->createdAt->format('Y-m-d H:i:s'),
            ],
            $this->audit->listForActor($current->accountId, 50),
        ) : [];

        $records = $this->excludingBots($this->characters->listByAccountId($current->accountId), $current->accountId);
        $characters = array_map(
            static fn (CharacterRecord $record): array => [
                'name' => $record->name,
                'level' => $record->level,
                'pending' => PlayerToolMessages::pendingChanges($record->atLogin),
            ],
            $records,
        );

        [$selectedName, $selectedGuid] = $this->selectedCharacter($request, $records);

        $query = $request->getQueryParams();
        $noticeCode = is_string($query['notice'] ?? null) ? $query['notice'] : '';
        $errorCode = is_string($query['error'] ?? null) ? $query['error'] : '';

        return $this->pages->renderPublicPage($request, $response, 'tools/player-tools.twig', [
            'characters' => $characters,
            'history' => $history,
            'csrf_token' => $this->http->sessionCsrfTokenFromRequest($request),
            'notice' => PlayerToolMessages::notice($noticeCode),
            'error' => PlayerToolMessages::error($errorCode),
            'selected_character' => $selectedName,
            'mail' => $this->mailRows($selectedGuid),
            'recovery_items' => $this->recoveryRows($selectedGuid),
        ]);
    }

    /**
     * The character the mail and recovery lists belong to: the one
     * named in ?character= when it is the account's own, else the
     * first character in the list.
     *
     * @param list<CharacterRecord> $records
     *
     * @return array{0: string, 1: int}
     */
    private function selectedCharacter(ServerRequestInterface $request, array $records): array
    {
        $byName = [];
        foreach ($records as $record) {
            $byName[$record->name] = $record->guid;
        }

        $requested = $request->getQueryParams()['character'] ?? null;
        if (is_string($requested) && isset($byName[$requested])) {
            return [$requested, $byName[$requested]];
        }

        if ($records === []) {
            return ['', 0];
        }

        return [$records[0]->name, $records[0]->guid];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function mailRows(int $characterGuid): array
    {
        if ($this->mailbox === null || $characterGuid < 1) {
            return [];
        }

        return array_map(
            static fn (MailboxMail $mail): array => [
                'id' => $mail->id,
                'subject' => $mail->subject,
                'sender_name' => $mail->senderName,
                'money' => $mail->money,
                'attachment_count' => $mail->attachmentCount,
                'delivered_at' => ProfileSessionSupport::formatUtc($mail->deliveredAt),
            ],
            $this->mailbox->listMail($characterGuid),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function recoveryRows(int $characterGuid): array
    {
        if ($this->mailbox === null || $characterGuid < 1) {
            return [];
        }

        return array_map(
            static fn (RecoveryItem $item): array => [
                'id' => $item->id,
                'label' => $item->itemName ?? ('Item #' . $item->itemEntry),
                'count' => $item->count,
                'deleted_at' => $item->deletedAt === null ? '' : ProfileSessionSupport::formatUtc($item->deletedAt),
            ],
            $this->mailbox->listRecoveryItems($characterGuid),
        );
    }

    public function unstuck(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->actions->unstuck($request, $response);
    }

    public function mailReturn(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->actions->mailReturn($request, $response);
    }

    public function itemRestore(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->actions->itemRestore($request, $response);
    }

    public function dump(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->actions->dump($request, $response);
    }

    public function rename(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->actions->rename($request, $response);
    }

    public function customise(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->actions->customise($request, $response);
    }

    public function raceChange(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->actions->raceChange($request, $response);
    }

    public function deletedRestore(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->actions->deletedRestore($request, $response);
    }

    private function authenticationRequired(ResponseInterface $response): ResponseInterface
    {
        return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
    }

    /**
     * @param list<CharacterRecord> $records
     *
     * @return list<CharacterRecord>
     */
    private function excludingBots(array $records, int $accountId): array
    {
        if ($this->bots === null) {
            return $records;
        }

        if ($this->bots->filterAccountIdsFor('profile', [$accountId]) === []) {
            return [];
        }

        $allowed = array_flip($this->bots->filterGuidsFor(
            'profile',
            array_map(static fn (CharacterRecord $record): int => $record->guid, $records),
        ));

        return array_values(array_filter(
            $records,
            static fn (CharacterRecord $record): bool => isset($allowed[$record->guid])
        ));
    }
}
