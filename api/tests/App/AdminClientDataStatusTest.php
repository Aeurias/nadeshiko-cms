<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Http\Support\AdminClientDataStatus;
use PHPUnit\Framework\TestCase;

final class AdminClientDataStatusTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/nadeshiko-client-data-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/public/assets/img/maps/azeroth-hd_files/17', 0777, true);
        mkdir($this->root . '/public/assets/img/maps/northrend-hd_files/16', 0777, true);
        mkdir($this->root . '/public/assets/img/maps/outland-hd_files/16', 0777, true);
        mkdir($this->root . '/public/assets/img/wow/class', 0777, true);
        mkdir($this->root . '/public/assets/img/wow/race', 0777, true);
        mkdir($this->root . '/public/assets/armory/icons', 0777, true);
        mkdir($this->root . '/resources/armory/dbc', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testEmptyDeploymentReportsMissingItems(): void
    {
        $summary = (new AdminClientDataStatus($this->root))->summary();

        self::assertSame(0, $summary['ready_count']);
        self::assertSame(7, $summary['total_count']);
        self::assertStringContainsString('setup-client-data.ps1', $summary['setup_command']);
        $states = array_column($summary['items'], 'state', 'key');
        self::assertSame('missing', $states['dbc']);
        self::assertSame('missing', $states['map_azeroth']);
        self::assertSame('optional', $states['model_data']);
    }

    public function testReadyItemsAreReported(): void
    {
        foreach ([
            'Achievement_3.3.5_12340.csv',
            'AchievementCategory_3.3.5_12340.csv',
            'GlyphProperties_3.3.5_12340.csv',
            'ItemDisplayInfo_3.3.5_12340.csv',
            'Item_3.3.5_12340.csv',
            'SpellIcon_3.3.5_12340.csv',
            'Talent_3.3.5_12340.csv',
            'TalentTab_3.3.5_12340.csv',
            'Spell_armory.csv',
        ] as $file) {
            touch($this->root . '/resources/armory/dbc/' . $file);
        }
        touch($this->root . '/public/assets/armory/icons/item.webp');
        foreach ([1, 2, 3, 4, 5, 6, 7, 8, 9, 11] as $id) {
            touch($this->root . '/public/assets/img/wow/class/' . $id . '.webp');
        }
        foreach ([1, 2, 3, 4, 5, 6, 7, 8, 10, 11] as $raceId) {
            foreach ([0, 1] as $gender) {
                touch($this->root . '/public/assets/img/wow/race/' . $raceId . '-' . $gender . '.webp');
            }
        }
        foreach (['azeroth' => 17, 'northrend' => 16, 'outland' => 16] as $name => $level) {
            touch($this->root . '/public/assets/img/maps/' . $name . '-hd_files/' . $level . '/0_0.webp');
            mkdir($this->root . '/public/assets/img/maps/' . $name . '-hd_files/11', 0777, true);
            for ($row = 0; $row < 2; $row++) {
                for ($col = 0; $col < 3; $col++) {
                    touch($this->root . '/public/assets/img/maps/' . $name . '-hd_files/11/' . $col . '_' . $row . '.webp');
                }
            }
            file_put_contents($this->root . '/public/assets/img/maps/' . $name . '.webp', 'fallback');
        }

        $summary = (new AdminClientDataStatus($this->root, 'https://example.test/modelviewer'))->summary();

        self::assertSame(7, $summary['ready_count']);
        self::assertSame(7, $summary['total_count']);
        self::assertSame('ready', array_column($summary['items'], 'state', 'key')['model_data']);
    }

    public function testUnrelatedFilesDoNotCountAsReady(): void
    {
        for ($i = 1; $i <= 9; $i++) {
            touch($this->root . '/resources/armory/dbc/table' . $i . '.csv');
            touch($this->root . '/public/assets/img/wow/class/' . $i . '.webp');
            touch($this->root . '/public/assets/img/wow/race/' . $i . '.webp');
        }

        $items = array_column((new AdminClientDataStatus($this->root))->items(), 'state', 'key');

        self::assertSame('missing', $items['dbc']);
        self::assertSame('missing', $items['player_icons']);
    }

    public function testEmptyFallbackIsReportedMissing(): void
    {
        foreach (['azeroth' => 17, 'northrend' => 16, 'outland' => 16] as $name => $level) {
            touch($this->root . '/public/assets/img/maps/' . $name . '-hd_files/' . $level . '/0_0.webp');
            mkdir($this->root . '/public/assets/img/maps/' . $name . '-hd_files/11', 0777, true);
            for ($row = 0; $row < 2; $row++) {
                for ($col = 0; $col < 3; $col++) {
                    touch($this->root . '/public/assets/img/maps/' . $name . '-hd_files/11/' . $col . '_' . $row . '.webp');
                }
            }
            touch($this->root . '/public/assets/img/maps/' . $name . '.webp');
        }

        $items = array_column((new AdminClientDataStatus($this->root))->items(), 'state', 'key');

        self::assertSame('missing', $items['map_azeroth']);
        self::assertSame('missing', $items['map_northrend']);
        self::assertSame('missing', $items['map_outland']);
    }

    public function testModelServerUsesViewerConfigResolver(): void
    {
        $appEnv = getenv('APP_ENV');
        $modelBase = getenv('ARMORY_MODEL_BASE');
        try {
            putenv('APP_ENV=local');
            putenv('ARMORY_MODEL_BASE');
            $local = AdminClientDataStatus::fromEnvironment($this->root)->items();
            $localModel = null;
            foreach ($local as $item) {
                if ($item['key'] === 'model_data') {
                    $localModel = $item;
                }
            }
            self::assertIsArray($localModel);
            self::assertSame('ready', $localModel['state']);
            self::assertSame('http://127.0.0.1:8090', $localModel['detail']);

            putenv('APP_ENV=production');
            putenv('ARMORY_MODEL_BASE=ftp://bad.example/path?token=secret');
            $fromEnvironment = AdminClientDataStatus::fromEnvironment($this->root)->items();
            $rejected = null;
            foreach ($fromEnvironment as $item) {
                if ($item['key'] === 'model_data') {
                    $rejected = $item;
                }
            }
            self::assertIsArray($rejected);
            self::assertSame('optional', $rejected['state']);
            self::assertStringNotContainsString('token', $rejected['detail']);
            self::assertStringNotContainsString('ftp://', $rejected['detail']);
        } finally {
            if ($appEnv === false) {
                putenv('APP_ENV');
            } else {
                putenv('APP_ENV=' . $appEnv);
            }
            if ($modelBase === false) {
                putenv('ARMORY_MODEL_BASE');
            } else {
                putenv('ARMORY_MODEL_BASE=' . $modelBase);
            }
        }
    }

    public function testIncompletePyramidIsReportedMissing(): void
    {
        touch($this->root . '/public/assets/img/maps/outland-hd_files/16/0_0.webp');
        touch($this->root . '/public/assets/img/maps/outland.webp');

        $summary = (new AdminClientDataStatus($this->root))->summary();

        $outland = null;
        foreach ($summary['items'] as $item) {
            if ($item['key'] === 'map_outland') {
                $outland = $item;
            }
        }
        self::assertIsArray($outland);
        self::assertSame('missing', $outland['state']);
        self::assertSame('tile pyramid incomplete', $outland['detail']);
    }

    private function remove(string $path): void
    {
        if (is_dir($path)) {
            $entries = scandir($path);
            if ($entries === false) {
                return;
            }
            foreach ($entries as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $child = $path . '/' . $entry;
                    if (is_dir($child)) {
                        $this->remove($child);
                    } else {
                        unlink($child);
                    }
                }
            }
            rmdir($path);
        } elseif (is_file($path)) {
            unlink($path);
        }
    }
}
