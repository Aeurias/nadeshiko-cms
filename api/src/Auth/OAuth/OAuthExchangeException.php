<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth\OAuth;

use RuntimeException;

/**
 * One failed OAuth code exchange.
 *
 * Providers always raise this with the fixed message
 * 'OAuth exchange failed.' and never chain the provider
 * error, so no provider detail, token or response body can
 * leak into a page, a log line copied from the message, or
 * a test failure that quotes it. Callers answer every
 * exchange failure with the same generic sign-in page.
 */
final class OAuthExchangeException extends RuntimeException
{
}
