<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Settings;

use RuntimeException;

/**
 * A stored secret could not be decrypted.
 *
 * SettingsEncryption throws this with one fixed message for
 * every failure — wrong prefix, malformed base64, truncated
 * payload, or a failed authentication tag — so the exception
 * never leaks why decryption failed or any part of the stored
 * value. The usual cause is a rotated APP_KEY: re-enter the
 * secret after a rotation.
 */
final class SettingsDecryptionException extends RuntimeException
{
}
