<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Armory;

/**
 * Talent tree and glyph data for the armory character pages, built
 * from the DBC exports and the character's learned spells.
 */
final class ArmoryTalents
{
    /**
     * Talent spell rows by class id, so both specs share one CSV pass.
     *
     * @var array<int, array<int, array<string, mixed>>>
     */
    private array $spellRowsByClass = [];

    /**
     * Spell icon lookups, shared by the glyph and tree views.
     *
     * @var null|array{bySpell: array<int, string>, byIcon: array<int, string>}
     */
    private ?array $spellIconCache = null;

    public function __construct(
        private readonly ArmoryDbc $dbc,
        private readonly ArmoryCharacterQueries $queries,
    ) {
    }

    /**
     * @return list<list<array{id: int, name: string, icon: string}>>
     */
    public function glyphSpells(int $guid): array
    {
        $glyphs = [[], []];
        $properties = $this->dbc->rows('GlyphProperties_3.3.5_12340.csv', ['id', 'spellId']);
        $byGlyph = [];
        foreach ($properties as $property) {
            $byGlyph[$property['id']] = (int) $property['spellId'];
        }

        $needed = [];
        foreach ($this->queries->glyphs($guid) as $group) {
            foreach ($group['glyphs'] as $glyphId) {
                if (isset($byGlyph[$glyphId])) {
                    $needed[$byGlyph[$glyphId]] = true;
                    $glyphs[$group['talentGroup']][] = $byGlyph[$glyphId];
                }
            }
        }

        $icons = $this->spellIconMap()['byIcon'];
        $names = [];
        $glyphIcons = [];
        $spells = $this->dbc->indexById('Spell_armory.csv', Armory::SPELL_FIELDS);
        foreach (array_keys($needed) as $spellId) {
            $spell = $spells[$spellId] ?? null;
            if ($spell === null) {
                continue;
            }
            $names[$spellId] = (string) $spell['nameLang0'];
            $glyphIcons[$spellId] = $icons[(int) $spell['spellIconId']] ?? '';
        }

        return array_values(array_map(
            static fn (array $spells): array => array_map(
                static fn (int $spellId): array => [
                    'id' => $spellId,
                    'name' => $names[$spellId] ?? ('Spell #' . $spellId),
                    'icon' => $glyphIcons[$spellId] ?? '',
                ],
                $spells,
            ),
            $glyphs,
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function trees(int $classId): array
    {
        $tabs = $this->dbc->rows('TalentTab_3.3.5_12340.csv', ['id', 'nameLang0', 'spellIconId', 'classMask']);
        $talentRows = $this->dbc->rows(
            'Talent_3.3.5_12340.csv',
            ['id', 'tabId', 'tierId', 'columnIndex', 'spellRank0', 'spellRank1', 'spellRank2', 'spellRank3', 'spellRank4', 'prereqTalent0', 'prereqTalent1', 'prereqTalent2', 'prereqRank0', 'prereqRank1', 'prereqRank2'],
        );
        $icons = $this->spellIconMap();

        $trees = [];
        foreach ($tabs as $tab) {
            if ((int) $tab['classMask'] !== (1 << ($classId - 1))) {
                continue;
            }
            $spells = [];
            foreach ($talentRows as $row) {
                if ((int) $row['tabId'] !== (int) $tab['id']) {
                    continue;
                }
                $spells[] = [...$row, 'icon' => $icons['bySpell'][(int) $row['spellRank0']] ?? ''];
            }
            $trees[] = [
                'name' => $tab['nameLang0'],
                'icon' => $icons['byIcon'][(int) $tab['spellIconId']] ?? '',
                'spells' => $spells,
            ];
        }

        return $trees;
    }

    /**
     * Icon names for the spells that appear in the talent trees, keyed by
     * spell id, plus every spell icon texture keyed by icon id (the tree
     * headers use the icon id directly).
     *
     * @return array{bySpell: array<int, string>, byIcon: array<int, string>}
     */
    private function spellIconMap(): array
    {
        if ($this->spellIconCache !== null) {
            return $this->spellIconCache;
        }

        $icons = $this->dbc->rows('SpellIcon_3.3.5_12340.csv', ['id', 'textureFilename']);
        $byIcon = [];
        foreach ($icons as $icon) {
            $byIcon[(int) $icon['id']] = self::iconName((string) $icon['textureFilename']);
        }

        $needed = [];
        foreach ($this->dbc->rows('Talent_3.3.5_12340.csv', ['spellRank0']) as $row) {
            $needed[(int) $row['spellRank0']] = true;
        }

        $bySpell = [];
        $spells = $this->dbc->indexById('Spell_armory.csv', Armory::SPELL_FIELDS);
        foreach (array_keys($needed) as $spellId) {
            $spell = $spells[$spellId] ?? null;
            if ($spell !== null) {
                $bySpell[$spellId] = $byIcon[(int) $spell['spellIconId']] ?? '';
            }
        }

        $this->spellIconCache = ['bySpell' => $bySpell, 'byIcon' => $byIcon];

        return $this->spellIconCache;
    }

    /**
     * @param list<int> $learnedSpells
     *
     * @return list<array<string, mixed>>
     */
    public function specTrees(int $classId, array $learnedSpells): array
    {
        $trees = $this->trees($classId);
        $spellRows = $this->talentSpellRows($trees, $classId);
        $cells = [];
        foreach ($trees as $tree) {
            foreach ($tree['spells'] as $spell) {
                $cells[(int) $spell['id']] = ['row' => (int) $spell['tierId'], 'column' => (int) $spell['columnIndex']];
            }
        }
        foreach ($trees as &$tree) {
            $points = 0;
            $talents = [];
            foreach ($tree['spells'] as $spell) {
                $ranks = array_values(array_filter(
                    [$spell['spellRank0'], $spell['spellRank1'], $spell['spellRank2'], $spell['spellRank3'], $spell['spellRank4']],
                    static fn (int|string $rank): bool => (int) $rank !== 0,
                ));
                $rank = 0;
                foreach ($ranks as $index => $rankSpell) {
                    if (in_array((int) $rankSpell, $learnedSpells, true)) {
                        $rank = $index + 1;
                    }
                }
                $points += $rank;
                $prereqs = [];
                for ($i = 0; $i <= 2; ++$i) {
                    $prereqId = (int) ($spell['prereqTalent' . $i] ?? 0);
                    if ($prereqId > 0 && isset($cells[$prereqId])) {
                        $prereqs[] = [
                            'fromRow' => $cells[$prereqId]['row'],
                            'fromColumn' => $cells[$prereqId]['column'],
                            'rank' => (int) ($spell['prereqRank' . $i] ?? 0),
                        ];
                    }
                }
                $talents[] = [
                    'column' => (int) $spell['columnIndex'],
                    'row' => (int) $spell['tierId'],
                    'prereqs' => $prereqs,
                    'icon' => $spell['icon'],
                    'rank' => $rank,
                    'maxRank' => count($ranks),
                    'spell' => (int) ($ranks[0] ?? 0),
                    'tooltip' => $this->talentTooltip($ranks, $rank, $spellRows),
                ];
            }
            usort($talents, static fn (array $a, array $b): int => [$a['column'], $a['row']] <=> [$b['column'], $b['row']]);
            $tree['points'] = $points;
            $tree['rows'] = max(array_map(static fn (array $talent): int => $talent['row'], $talents === [] ? [['row' => 0]] : $talents)) + 1;
            $tree['talents'] = $talents;
        }

        return $trees;
    }

    /**
     * Spell rows for every talent rank spell in the trees, keyed by
     * spell id, streamed so only the needed rows are held.
     *
     * @param list<array<string, mixed>> $trees
     *
     * @return array<int, array<string, mixed>>
     */
    private function talentSpellRows(array $trees, int $classId): array
    {
        if (isset($this->spellRowsByClass[$classId])) {
            return $this->spellRowsByClass[$classId];
        }

        $needed = [];
        foreach ($trees as $tree) {
            foreach ($tree['spells'] as $spell) {
                for ($i = 0; $i <= 4; ++$i) {
                    $spellId = (int) ($spell['spellRank' . $i] ?? 0);
                    if ($spellId > 0) {
                        $needed[$spellId] = true;
                    }
                }
            }
        }
        if ($needed === []) {
            return $this->spellRowsByClass[$classId] = [];
        }

        $spells = $this->dbc->indexById('Spell_armory.csv', Armory::SPELL_FIELDS);
        $byId = [];
        foreach (array_keys($needed) as $spellId) {
            $row = $spells[$spellId] ?? null;
            if ($row !== null) {
                $byId[$spellId] = $row;
            }
        }

        return $this->spellRowsByClass[$classId] = $byId;
    }

    /**
     * Tooltip data for one talent: the name and description of the
     * spell at the character's current rank (rank 1 when unlearned).
     *
     * @param list<int|string> $ranks
     * @param array<int, array<string, mixed>> $spellRows
     *
     * @return array{name: string, rank: string, description: string}|null
     */
    private function talentTooltip(array $ranks, int $rank, array $spellRows): ?array
    {
        $spellId = (int) ($rank > 0 ? ($ranks[$rank - 1] ?? 0) : ($ranks[0] ?? 0));
        $row = $spellRows[$spellId] ?? null;
        if ($row === null) {
            return null;
        }

        $name = (string) ($row['nameLang0'] ?? '');
        $description = ArmoryItemTooltip::formatSpellDescription($row, $spellRows);
        if ($name === '' && $description === '') {
            return null;
        }

        return [
            'name' => $name,
            'rank' => 'Rank ' . $rank . '/' . count($ranks),
            'description' => $description,
        ];
    }

    public static function iconName(string $texturePath): string
    {
        $name = str_replace(['interface\\icons\\', 'interface\\spellbook\\'], '', strtolower($texturePath));
        $name = trim($name, " .");

        // Some DBC entries carry spaces ('achievement_leader_ thrall'),
        // while the icon files are named with underscores.
        return preg_replace('/_+/', '_', str_replace(' ', '_', $name)) ?? $name;
    }
}
