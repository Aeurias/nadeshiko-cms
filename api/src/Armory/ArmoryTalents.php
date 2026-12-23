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
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function trees(int $classId): array
    {
        if ($classId < 1 || $classId > 11) {
            return [];
        }

        $tabs = $this->dbc->rows('TalentTab_3.3.5_12340.csv', ['id', 'nameLang0', 'spellIconId', 'classMask']);
        $talentRows = $this->dbc->rows(
            'Talent_3.3.5_12340.csv',
            ['id', 'tabId', 'tierId', 'columnIndex', 'spellRank0', 'spellRank1', 'spellRank2', 'spellRank3', 'spellRank4', 'prereqTalent0', 'prereqTalent1', 'prereqTalent2', 'prereqRank0', 'prereqRank1', 'prereqRank2'],
        );
        $neededIcons = [];
        foreach ($talentRows as $row) {
            $neededIcons[(int) $row['spellRank0']] = true;
        }
        $icons = $this->spellIconMap(array_keys($neededIcons));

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
    /**
     * @param list<int> $neededSpellIds Spell ids whose icons the trees need.
     *
     * @return array{bySpell: array<int, string>, byIcon: array<int, string>}
     */
    private function spellIconMap(array $neededSpellIds): array
    {
        if ($this->spellIconCache !== null) {
            return $this->spellIconCache;
        }

        $icons = $this->dbc->rows('SpellIcon_3.3.5_12340.csv', ['id', 'textureFilename']);
        $byIcon = [];
        foreach ($icons as $icon) {
            $byIcon[(int) $icon['id']] = self::iconName((string) $icon['textureFilename']);
        }

        $bySpell = [];
        $spells = $this->dbc->rowsById('Spell_armory.csv', ['id', 'spellIconId'], $neededSpellIds);
        foreach ($spells as $spellId => $spell) {
            $bySpell[$spellId] = $byIcon[(int) $spell['spellIconId']] ?? '';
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
        $cells = TalentTreeLinks::cells($trees);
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
                            'link' => TalentTreeLinks::link(
                                $cells[$prereqId]['column'],
                                $cells[$prereqId]['row'],
                                (int) $spell['columnIndex'],
                                (int) $spell['tierId'],
                            ),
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
            $tree['rows'] = TalentTreeLinks::rows($talents);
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

        return $this->spellRowsByClass[$classId] = $this->dbc->rowsById(
            'Spell_armory.csv',
            Armory::SPELL_FIELDS,
            array_keys($needed),
        );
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
        $description = ArmorySpellText::formatSpellDescription($row, $spellRows);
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
        $name = preg_replace('/\.(tga|blp)$/', '', $name) ?? $name;

        // Some DBC entries carry spaces ('achievement_leader_ thrall'),
        // while the icon files are named with underscores. The same
        // whitelist as scripts/convert-armory-icons.py keeps the URL and
        // the generated file name in agreement (and the value safe in a
        // CSS url()).
        $name = preg_replace('/_+/', '_', str_replace(' ', '_', $name)) ?? $name;

        return preg_replace('/[^a-z0-9_-]/', '', $name) ?? $name;
    }
}
