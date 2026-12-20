<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tool;

use RuntimeException;

/**
 * The target character is not available to this actor.
 *
 * Tool classes throw this with the one fixed message
 * 'Character not found for this account.' for both a missing
 * character and a character owned by another account, so the
 * response never reveals whether the name exists at all.
 */
final class ToolAccessException extends RuntimeException
{
}
