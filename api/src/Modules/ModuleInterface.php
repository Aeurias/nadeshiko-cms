<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Modules;

/**
 * One deployment extension.
 *
 * A module lives in its own directory under MODULES_DIR with a
 * module.php file that returns an instance of this interface. The
 * loader calls register() once per request, before routing, and the
 * module attaches listeners to the registry.
 */
interface ModuleInterface
{
    /**
     * Stable machine name, lowercase with hyphens, used in logs and
     * to de-duplicate a module loaded twice.
     */
    public function name(): string;

    /**
     * Attach listeners. Runs once per request; keep it cheap and
     * never touch the network or the database here.
     */
    public function register(ModuleRegistry $registry): void;
}
