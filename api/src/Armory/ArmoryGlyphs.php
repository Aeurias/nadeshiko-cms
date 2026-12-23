<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Armory;

/**
 * Glyphs for the armory character pages: the character's socketed glyphs
 * grouped by talent group, with their spell names and icons.
 */
final class ArmoryGlyphs
{
    /**
     * Spell icon names keyed by icon id.
     *
     * @var null|array<int, string>
     */
    private ?array $iconNames = null;

    public function __construct(
        private readonly ArmoryDbc $dbc,
        private readonly ArmoryCharacterRepositoryInterface $queries,
    ) {
    }

    /**
     * @return list<list<array{id: int, name: string, icon: string, kind: string}>>
     */
    public function glyphSpells(int $guid): array
    {
        $glyphs = [[], []];
        $byGlyph = [];
        foreach ($this->dbc->rows('GlyphProperties_3.3.5_12340.csv', ['id', 'spellId']) as $property) {
            $byGlyph[$property['id']] = (int) $property['spellId'];
        }

        $needed = [];
        $kinds = [];
        foreach ($this->queries->glyphs($guid) as $group) {
            $talentGroup = $group['talentGroup'];
            if ($talentGroup !== 0 && $talentGroup !== 1) {
                continue;
            }
            foreach ($group['glyphs'] as $glyph) {
                $spellId = $byGlyph[$glyph['id']] ?? 0;
                if ($spellId > 0) {
                    $needed[$spellId] = true;
                    $glyphs[$talentGroup][] = $spellId;
                    // Slots 1, 4 and 6 (0-based 0, 3, 5) are the major
                    // sockets in 3.3.5; the client unlocks them by level.
                    $kinds[$spellId] = in_array($glyph['slot'], [0, 3, 5], true) ? 'Major' : 'Minor';
                }
            }
        }

        $icons = $this->iconNames();
        $names = [];
        $glyphIcons = [];
        $spells = $this->dbc->rowsById('Spell_armory.csv', Armory::SPELL_FIELDS, array_keys($needed));
        foreach (array_keys($needed) as $spellId) {
            $spell = $spells[$spellId] ?? null;
            if ($spell === null) {
                continue;
            }
            $names[$spellId] = (string) $spell['nameLang0'];
            $glyphIcons[$spellId] = $icons[(int) $spell['spellIconId']] ?? '';
        }

        return array_map(
            static fn (array $spells): array => array_map(
                static fn (int $spellId): array => [
                    'id' => $spellId,
                    'name' => $names[$spellId] ?? ('Spell #' . $spellId),
                    'icon' => $glyphIcons[$spellId] ?? '',
                    'kind' => $kinds[$spellId] ?? 'Major',
                ],
                $spells,
            ),
            $glyphs,
        );
    }

    /**
     * @return array<int, string>
     */
    private function iconNames(): array
    {
        if ($this->iconNames !== null) {
            return $this->iconNames;
        }

        $this->iconNames = [];
        foreach ($this->dbc->rows('SpellIcon_3.3.5_12340.csv', ['id', 'textureFilename']) as $icon) {
            $this->iconNames[(int) $icon['id']] = ArmoryTalents::iconName((string) $icon['textureFilename']);
        }

        return $this->iconNames;
    }
}
