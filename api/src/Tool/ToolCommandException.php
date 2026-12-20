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
 * A SOAP tool command could not be run or did not succeed.
 *
 * The message is always the fixed 'SOAP command failed.' text:
 * transport faults can echo the command, the endpoint or the
 * credential outcome, and none of that may reach a log, an audit
 * row or a browser page. Callers audit the exception class only.
 */
final class ToolCommandException extends RuntimeException
{
}
