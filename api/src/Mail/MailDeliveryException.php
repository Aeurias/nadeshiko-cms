<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Mail;

use RuntimeException;

/**
 * A mail transport failed to deliver one message.
 *
 * Implementations throw this instead of leaking transport errors,
 * and the message must never contain email bodies, recipient
 * addresses in full, or live tokens. Callers treat delivery as
 * best-effort: see the auth handlers' identical reset answers.
 */
final class MailDeliveryException extends RuntimeException
{
}
