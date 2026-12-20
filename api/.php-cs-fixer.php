<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

return (new Config())
    ->setRiskyAllowed(false)
    ->setRules([
        '@PSR12' => true,
        'header_comment' => [
            'header' => "Copyright (c) 2026 Nadeshiko\nLicensed under the EUPL.\nSPDX-License-Identifier: EUPL-1.2",
            'location' => 'after_open',
            'separate' => 'bottom',
        ],
    ])
    ->setFinder(
        Finder::create()
            ->in([__DIR__ . '/src', __DIR__ . '/tests', __DIR__ . '/public'])
            ->name('*.php'),
    );
