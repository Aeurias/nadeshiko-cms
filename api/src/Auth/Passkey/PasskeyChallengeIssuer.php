<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Auth\Passkey;

use Closure;
use DateInterval;
use DateTimeImmutable;

/**
 * Mints and persists single-use passkey challenges.
 *
 * Expired rows are swept before the new challenge is written. Expired
 * challenges can never be consumed, so the sweep keeps storage bounded
 * when the unauthenticated options endpoint is flooded.
 */
final class PasskeyChallengeIssuer
{
    public const int TTL_SECONDS = 300;

    public const int CHALLENGE_BYTES = 32;

    /** @var Closure(): DateTimeImmutable */
    private readonly Closure $clock;

    /** @param Closure(): DateTimeImmutable $clock */
    public function __construct(
        private readonly PasskeyChallengeRepositoryInterface $challenges,
        Closure $clock,
    ) {
        $this->clock = $clock;
    }

    public function issue(?int $accountId, string $purpose): string
    {
        $now = ($this->clock)();
        $this->challenges->deleteExpired($now);

        $challenge = random_bytes(self::CHALLENGE_BYTES);
        $this->challenges->save(
            $accountId,
            $purpose,
            $challenge,
            $now->add(new DateInterval('PT' . self::TTL_SECONDS . 'S')),
        );

        return $challenge;
    }
}
