<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http\Support;

use App\Armory\ArmoryViewerConfig;

/**
 * Read-only readiness summary for the operator-generated client data.
 *
 * The CMS does not bundle World of Warcraft art. The admin settings page
 * shows which generated pieces are already present on this deployment so
 * an administrator knows whether the one-command setup still needs to run.
 */
final readonly class AdminClientDataStatus
{
    private const array DBC_FILES = [
        'Achievement_3.3.5_12340.csv',
        'AchievementCategory_3.3.5_12340.csv',
        'GlyphProperties_3.3.5_12340.csv',
        'ItemDisplayInfo_3.3.5_12340.csv',
        'Item_3.3.5_12340.csv',
        'SpellIcon_3.3.5_12340.csv',
        'Talent_3.3.5_12340.csv',
        'TalentTab_3.3.5_12340.csv',
        'Spell_armory.csv',
    ];

    private const array CLASS_ICON_IDS = [1, 2, 3, 4, 5, 6, 7, 8, 9, 11];

    private const array RACE_ICON_IDS = [1, 2, 3, 4, 5, 6, 7, 8, 10, 11];

    public function __construct(
        private string $appRoot,
        private string $modelBase = '',
    ) {
    }

    public static function fromEnvironment(string $appRoot): self
    {
        return new self($appRoot, ArmoryViewerConfig::base());
    }

    /**
     * @return array{
     *     items: list<array{key: string, label: string, state: string, detail: string}>,
     *     ready_count: int,
     *     total_count: int,
     *     setup_command: string
     * }
     */
    public function summary(): array
    {
        $items = $this->items();
        $ready = 0;
        foreach ($items as $item) {
            if ($item['state'] === 'ready') {
                $ready++;
            }
        }

        return [
            'items' => $items,
            'ready_count' => $ready,
            'total_count' => count($items),
            'setup_command' => '.\scripts\setup-client-data.ps1 -Client "C:\World of Warcraft"',
        ];
    }

    /**
     * @return list<array{key: string, label: string, state: string, detail: string}>
     */
    public function items(): array
    {
        $assets = $this->appRoot . '/public/assets';
        $dbcCount = $this->countPresent($this->appRoot . '/resources/armory/dbc', self::DBC_FILES);
        $armoryIcons = $this->countFiles($assets . '/armory/icons', 'webp');
        $classIcons = $this->countPresent(
            $assets . '/img/wow/class',
            array_map(static fn (int $id): string => $id . '.webp', self::CLASS_ICON_IDS),
        );
        $raceIcons = $this->countPresent(
            $assets . '/img/wow/race',
            self::raceIconFiles(),
        );
        $dbcExpected = count(self::DBC_FILES);
        $classExpected = count(self::CLASS_ICON_IDS);
        $raceExpected = count(self::RACE_ICON_IDS) * 2;

        $items = [
            $this->item('dbc', 'DBC exports', $dbcCount === $dbcExpected ? 'ready' : 'missing', $dbcCount . ' of ' . $dbcExpected . ' CSV tables'),
            $this->item('armory_icons', 'Armory icons', $armoryIcons > 0 ? 'ready' : 'missing', $armoryIcons . ' WebP icons'),
            $this->item('player_icons', 'Class and race icons', ($classIcons === $classExpected && $raceIcons === $raceExpected) ? 'ready' : 'missing', $classIcons . ' class, ' . $raceIcons . ' race'),
        ];

        foreach (self::maps() as $key => [$label, $folder, $level, $width, $height]) {
            $hasTiles = is_file($assets . '/img/maps/' . $folder . '/' . $level . '/0_0.webp');
            $hasFallbackLevel = $this->hasCompleteFallbackLevel($assets . '/img/maps/' . $folder, $level, $width, $height);
            $fallbackPath = $assets . '/img/maps/' . $key . '.webp';
            $hasFallback = is_file($fallbackPath) && @filesize($fallbackPath) > 0;
            $state = ($hasTiles && $hasFallbackLevel && $hasFallback) ? 'ready' : 'missing';
            if (!$hasTiles) {
                $detail = 'no rendered tiles';
            } elseif (!$hasFallbackLevel) {
                $detail = 'tile pyramid incomplete';
            } elseif (!$hasFallback) {
                $detail = 'tiles ready, fallback missing';
            } else {
                $detail = 'tiles and fallback ready';
            }
            $items[] = $this->item('map_' . $key, $label . ' map', $state, $detail);
        }

        $items[] = $this->item(
            'model_data',
            'Armory model data server',
            $this->modelBase !== '' ? 'ready' : 'optional',
            $this->modelBase !== '' ? $this->modelBase : 'ARMORY_MODEL_BASE is not set; the 3D viewer is hidden',
        );

        return $items;
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: int, 3: int, 4: int}>
     */
    private static function maps(): array
    {
        return [
            'azeroth' => ['Azeroth', 'azeroth-hd_files', 17, 73776, 55905],
            'northrend' => ['Northrend', 'northrend-hd_files', 16, 37031, 28061],
            'outland' => ['Outland', 'outland-hd_files', 16, 36052, 27319],
        ];
    }

    private function hasCompleteFallbackLevel(string $folder, int $level, int $width, int $height): bool
    {
        $shift = $level - 11;
        $levelWidth = (int) ceil($width / (2 ** $shift));
        $levelHeight = (int) ceil($height / (2 ** $shift));
        $cols = (int) ceil($levelWidth / 512);
        $rows = (int) ceil($levelHeight / 512);
        for ($row = 0; $row < $rows; $row++) {
            for ($col = 0; $col < $cols; $col++) {
                if (!is_file($folder . '/11/' . $col . '_' . $row . '.webp')) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @return array{key: string, label: string, state: string, detail: string}
     */
    private function item(string $key, string $label, string $state, string $detail): array
    {
        return ['key' => $key, 'label' => $label, 'state' => $state, 'detail' => $detail];
    }

    private function countFiles(string $directory, string $extension): int
    {
        if (!is_dir($directory)) {
            return 0;
        }

        $entries = scandir($directory);
        if ($entries === false) {
            return 0;
        }

        $count = 0;
        foreach ($entries as $entry) {
            if (strtolower(pathinfo($entry, PATHINFO_EXTENSION)) === $extension) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param list<string> $files
     */
    private function countPresent(string $directory, array $files): int
    {
        $count = 0;
        foreach ($files as $file) {
            if (is_file($directory . '/' . $file)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @return list<string>
     */
    private static function raceIconFiles(): array
    {
        $files = [];
        foreach (self::RACE_ICON_IDS as $raceId) {
            foreach ([0, 1] as $gender) {
                $files[] = $raceId . '-' . $gender . '.webp';
            }
        }

        return $files;
    }
}
