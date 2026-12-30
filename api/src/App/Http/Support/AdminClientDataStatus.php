<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http\Support;

/**
 * Read-only readiness summary for the operator-generated client data.
 *
 * The CMS does not bundle World of Warcraft art. The admin settings page
 * shows which generated pieces are already present on this deployment so
 * an administrator knows whether the one-command setup still needs to run.
 */
final readonly class AdminClientDataStatus
{
    private const DBC_EXPECTED = 9;

    public function __construct(
        private string $appRoot,
        private string $modelBase = '',
    ) {
    }

    public static function fromEnvironment(string $appRoot): self
    {
        $modelBase = getenv('ARMORY_MODEL_BASE');
        $modelBase = is_string($modelBase) ? trim($modelBase) : '';

        return new self($appRoot, $modelBase);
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
        $dbcCount = $this->countFiles($this->appRoot . '/resources/armory/dbc', 'csv');
        $armoryIcons = $this->countFiles($assets . '/armory/icons', 'webp');
        $classIcons = $this->countFiles($assets . '/img/wow/class', 'webp');
        $raceIcons = $this->countFiles($assets . '/img/wow/race', 'webp');

        $items = [
            $this->item('dbc', 'DBC exports', $dbcCount >= self::DBC_EXPECTED ? 'ready' : 'missing', $dbcCount . ' of ' . self::DBC_EXPECTED . ' CSV tables'),
            $this->item('armory_icons', 'Armory icons', $armoryIcons > 0 ? 'ready' : 'missing', $armoryIcons . ' WebP icons'),
            $this->item('player_icons', 'Class and race icons', ($classIcons >= 10 && $raceIcons >= 20) ? 'ready' : 'missing', $classIcons . ' class, ' . $raceIcons . ' race'),
        ];

        foreach (self::maps() as $key => [$label, $folder, $level]) {
            $hasTiles = is_file($assets . '/img/maps/' . $folder . '/' . $level . '/0_0.webp');
            $hasFallback = is_file($assets . '/img/maps/' . $key . '.webp');
            $state = ($hasTiles && $hasFallback) ? 'ready' : 'missing';
            $detail = $hasTiles
                ? ($hasFallback ? 'tiles and fallback ready' : 'tiles ready, fallback missing')
                : 'no rendered tiles';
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
     * @return array<string, array{0: string, 1: string, 2: int}>
     */
    private static function maps(): array
    {
        return [
            'azeroth' => ['Azeroth', 'azeroth-hd_files', 17],
            'northrend' => ['Northrend', 'northrend-hd_files', 16],
            'outland' => ['Outland', 'outland-hd_files', 16],
        ];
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
            if (strtolower(pathinfo($entry, PATHINFO_EXTENSION)) === $extension
                && is_file($directory . '/' . $entry)) {
                $count++;
            }
        }

        return $count;
    }
}
