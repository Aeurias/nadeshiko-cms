<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Armory;

/**
 * Shared armory context: the DBC reader, the game database handles and
 * the display settings the views need.
 */
final class Armory
{
    /**
     * The Spell export columns the armory reads, in one canonical
     * order so every lookup shares a single cached index.
     *
     * @var list<string>
     */
    public const array SPELL_FIELDS = [
        'id',
        'nameLang0',
        'descriptionLang0',
        'spellIconId',
        'effectBasePoints0',
        'effectBasePoints1',
        'effectBasePoints2',
        'effectDieSides0',
        'effectDieSides1',
        'effectDieSides2',
    ];

    /**
     * @var null|\Closure(): \PDO
     */
    private readonly ?\Closure $worldFactory;

    private ?\PDO $worldConnection = null;

    /**
     * @param \PDO|\Closure(): \PDO|null $world A live handle, or a factory
     *        that connects only when {@see world()} is first called, so
     *        pages that never read the world database never pay for it.
     */
    public function __construct(
        public readonly ArmoryDbc $dbc,
        public readonly \PDO $characters,
        \PDO|\Closure|null $world,
        public readonly string $realmName,
        public readonly string $realmId,
        public readonly ?\PDO $auth,
        public readonly string $assetBase,
        public readonly string $iconBase,
        public readonly bool $hideGameMasters = true,
    ) {
        if ($world instanceof \PDO) {
            $this->worldConnection = $world;
            $this->worldFactory = null;
        } else {
            $this->worldFactory = $world;
        }
    }

    public function world(): \PDO
    {
        if ($this->worldConnection === null) {
            if ($this->worldFactory === null) {
                throw new \RuntimeException('The armory world database is not configured.');
            }
            $this->worldConnection = ($this->worldFactory)();
        }

        return $this->worldConnection;
    }
}
