<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Characters\RaceClassNames;
use App\Characters\BotExclusionService;
use App\Characters\CharacterRecord;
use App\Characters\CharacterRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The account's characters page.
 *
 * Characters come only from the signed-in session's account id,
 * never from request input. When bot exclusion is wired, one
 * snapshot filters out excluded characters before rendering.
 * Class and race ids map through the fixed 3.3.5a name tables;
 * unknown ids render as 'Unknown'.
 */
final class ProfileCharactersHandler
{
    public function __construct(
        private readonly ProfileSessionResolver $resolver,
        private readonly CharacterRepositoryInterface $characters,
        private readonly ?BotExclusionService $bots,
        private readonly AuthPageRenderer $pages,
    ) {
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $current = $this->resolver->resolve($request);
        if ($current === null) {
            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        $records = $this->characters->listByAccountId($current->accountId);
        $records = $this->excludingBots($records, $current->accountId);

        $characters = [];
        foreach ($records as $record) {
            $characters[] = [
                'name' => $record->name,
                'level' => $record->level,
                'class_name' => RaceClassNames::className($record->classId),
                'race_name' => RaceClassNames::raceName($record->raceId),
                'online' => $record->online,
                'class_id' => $record->classId,
                'race_id' => $record->raceId,
            ];
        }

        return $this->pages->renderPublicPage($request, $response, 'profile/characters.twig', [
            'characters' => $characters,
        ]);
    }

    /**
     * @param list<CharacterRecord> $records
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

        $allowedGuids = array_flip($this->bots->filterGuidsFor('profile', array_map(
            static fn (CharacterRecord $record): int => $record->guid,
            $records,
        )));

        return array_values(array_filter(
            $records,
            static fn (CharacterRecord $record): bool => isset($allowedGuids[$record->guid]),
        ));
    }
}
