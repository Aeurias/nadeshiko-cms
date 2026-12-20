<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Modules;

use Throwable;

/**
 * Finds and registers modules from a deployment directory.
 *
 * Layout: MODULES_DIR/<module-name>/module.php, where module.php
 * returns a ModuleInterface. Directories are loaded in name order so
 * behaviour is deterministic. One broken module is logged (class name
 * only, never a message that might quote a path or a secret) and
 * skipped; the rest still load. An empty or missing directory means
 * no modules, which is the default.
 */
final class ModuleLoader
{
    /**
     * @return list<string> names of the loaded modules, in load order
     */
    public function load(string $modulesDirectory, ModuleRegistry $registry): array
    {
        $directory = trim($modulesDirectory);
        if ($directory === '' || !is_dir($directory)) {
            return [];
        }

        $entries = scandir($directory);
        if ($entries === false) {
            return [];
        }
        sort($entries);

        $loaded = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $moduleFile = $directory . DIRECTORY_SEPARATOR . $entry . DIRECTORY_SEPARATOR . 'module.php';
            if (!is_file($moduleFile)) {
                continue;
            }

            $snapshot = $registry->snapshot();
            try {
                $module = require $moduleFile;
                if (!$module instanceof ModuleInterface) {
                    error_log('nadeshiko-cms: module ' . $entry . ' did not return a ModuleInterface; skipped');

                    continue;
                }

                if (in_array($module->name(), $loaded, true)) {
                    continue;
                }

                $module->register($registry);
                $loaded[] = $module->name();
            } catch (Throwable $exception) {
                $registry->restore($snapshot);
                error_log('nadeshiko-cms: module ' . $entry . ' failed (' . $exception::class . '); skipped');
            }
        }

        return $loaded;
    }
}
