<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use App\App\Http\AuthPageRenderer;
use App\App\Http\HttpSupport;
use App\App\Http\PlayerToolsHandler;
use App\App\Http\ProfileSessionResolver;
use App\Characters\BotExclusionService;
use App\Characters\CharacterRepositoryInterface;
use App\Characters\MailboxRepositoryInterface;
use App\Settings\SiteSettingsService;
use App\Tool\CharacterDumpTool;
use App\Tool\CustomiseTool;
use App\Tool\DeletedRestoreTool;
use App\Tool\ItemRestoreTool;
use App\Tool\MailReturnTool;
use App\Tool\RaceChangeTool;
use App\Tool\RenameTool;
use App\Tool\SoapGateway;
use App\Tool\ToolAuditRepositoryInterface;
use App\Tool\UnstuckTool;

final readonly class PlayerToolsHandlerWiring
{
    public function __construct(
        private ProfileSessionResolver $profileResolver,
        private HttpSupport $http,
        private CharacterRepositoryInterface $characters,
        private AuthPageRenderer $pages,
        private ?BotExclusionService $bots,
        private SiteSettingsService $settings,
        private ToolAuditRepositoryInterface $audit,
    ) {
    }

    /**
     * @return array{playerTools: PlayerToolsHandler, characterDump: CharacterDumpTool}
     */
    public function build(
        SoapGateway $soap,
        ?MailboxRepositoryInterface $mailbox = null,
    ): array {
        $characterDump = new CharacterDumpTool($this->characters, $soap);

        return [
            'playerTools' => new PlayerToolsHandler(
                $this->profileResolver,
                $this->http,
                $this->characters,
                new UnstuckTool($this->characters, $soap),
                new MailReturnTool($this->characters, $soap),
                new ItemRestoreTool($this->characters, $soap),
                $characterDump,
                $this->pages,
                $this->bots,
                new RenameTool($this->characters, $soap),
                new CustomiseTool($this->characters, $soap),
                new RaceChangeTool($this->characters, $soap),
                new DeletedRestoreTool($soap),
                $this->audit,
                $this->settings,
                $mailbox,
            ),
            'characterDump' => $characterDump,
        ];
    }
}
