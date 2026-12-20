<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Characters\CharacterRepositoryInterface;
use App\Tool\CharacterDumpTool;
use App\Tool\SoapCommandTemplates;
use App\Tool\ToolAccessException;
use App\Tool\ToolCommandException;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Character pdump transfer: dump as the owner, load as the admin.
 */
final class AdminOpsPdumpTransfer
{
    private const string FILENAME_PATTERN = '/^[a-z0-9][a-z0-9_.-]{0,63}\.sql$/i';

    public function __construct(
        private readonly AdminOpsRequestGate $gate,
        private readonly ?CharacterRepositoryInterface $characters,
        private readonly ?CharacterDumpTool $characterDump,
    ) {
    }

    public function transfer(
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): ResponseInterface {
        $gate = $this->gate->gate($request, $response);
        if ($gate instanceof ResponseInterface) {
            return $gate;
        }
        $admin = $gate['admin'];
        $values = $gate['values'];

        $filename = trim(HttpSupport::stringValue($values, 'filename'));
        if (preg_match(self::FILENAME_PATTERN, $filename) !== 1) {
            return HttpSupport::jsonResponse($response, 400, ['error' => 'invalid_filename']);
        }

        if (HttpSupport::stringValue($values, 'confirm') !== '1') {
            return HttpSupport::jsonResponse($response, 400, ['error' => 'confirmation_required']);
        }

        $characterName = trim(HttpSupport::stringValue($values, 'character'));
        if ($characterName === '') {
            return HttpSupport::jsonResponse($response, 400, ['error' => 'invalid_character']);
        }

        if ($this->characters === null || $this->characterDump === null) {
            return HttpSupport::jsonResponse($response, 503, ['error' => 'tool_unavailable']);
        }

        $character = $this->characters->findByName($characterName);
        if ($character === null) {
            return HttpSupport::jsonResponse($response, 404, ['error' => 'character_not_found']);
        }

        if ($character->online) {
            return HttpSupport::jsonResponse($response, 409, ['error' => 'character_online']);
        }

        try {
            // dump() checks the character belongs to the actor, so
            // it runs as the owning account; the load back is the
            // admin action. The gateway derives the dump filename
            // from the stored name, so the load reuses that same
            // derived filename.
            $this->characterDump->dump($character->accountId, $character->name);
            $dumpFilename = SoapCommandTemplates::dumpFileName($character->name);
            $this->characterDump->load($admin->accountId, $dumpFilename, $character->name);
        } catch (ToolAccessException|ToolCommandException|InvalidArgumentException) {
            return HttpSupport::jsonResponse($response, 502, ['error' => 'tool_failed']);
        }

        return HttpSupport::jsonResponse($response, 200, ['status' => 'ok']);
    }
}
