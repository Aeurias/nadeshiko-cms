<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth;

use RuntimeException;

/**
 * An admin bootstrap step could not be carried out.
 *
 * AdminBootstrapService throws this with one of three fixed
 * messages only: 'Account not found.', 'Account email is not
 * verified.', or 'Cannot remove the last admin.'. Callers must
 * never add a username, email address or account id to the
 * message, so failures stay safe to log and to show.
 */
final class AdminBootstrapException extends RuntimeException
{
}
