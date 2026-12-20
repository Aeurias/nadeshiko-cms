<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth;

/**
 * How a cms_accounts row first came to exist.
 *
 * Set at insert and never updated: 'registration' when the row is
 * created with a new game account, 'claim' when an existing game
 * account binds to the CMS at its first sign-in.
 */
enum CmsAccountSource: string
{
    case Registration = 'registration';
    case Claim = 'claim';
}
