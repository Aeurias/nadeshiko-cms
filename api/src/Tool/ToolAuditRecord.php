<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tool;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * One stored tool run row, as the repository keeps it.
 *
 * tool holds the SoapGateway template key ('character.unstuck',
 * 'send.items', 'mail.return', 'item.restore',
 * 'character.pdump'). itemId is the tool's numeric subject id:
 * the item entry for 'send.items', the recovery-item id for
 * 'item.restore', and the mail id for 'mail.return'; it is null
 * for tools with no numeric subject.
 *
 * Nullable strings are trimmed, empty becomes null, invalid
 * UTF-8 becomes null, and every value is capped at its column
 * length in code points by mb_substr, so a long value can never
 * split a multibyte character or fail a strict-mode insert.
 * No command text or credential is ever carried here.
 */
final readonly class ToolAuditRecord
{
    private const TOOL_MAX_CODE_POINTS = 32;
    private const CHARACTER_NAME_MAX_CODE_POINTS = 12;
    private const ERROR_CLASS_MAX_CODE_POINTS = 64;

    public string $tool;
    public ?string $characterName;
    public ?string $errorClass;

    public function __construct(
        public int $id,
        public int $actorAccountId,
        string $tool,
        ?string $characterName,
        public ?int $itemId,
        public bool $success,
        ?string $errorClass,
        public DateTimeImmutable $createdAt,
    ) {
        if ($this->id < 1) {
            throw new InvalidArgumentException('Tool audit id must be positive.');
        }

        if ($this->actorAccountId < 1) {
            throw new InvalidArgumentException('Tool audit actor account id must be positive.');
        }

        if ($this->itemId !== null && $this->itemId < 1) {
            throw new InvalidArgumentException('Tool audit item id must be positive when set.');
        }

        $this->tool = self::normaliseTool($tool);
        $this->characterName = self::normaliseNullable(
            $characterName,
            self::CHARACTER_NAME_MAX_CODE_POINTS,
        );
        $this->errorClass = self::normaliseNullable(
            $errorClass,
            self::ERROR_CLASS_MAX_CODE_POINTS,
        );
    }

    private static function normaliseTool(string $tool): string
    {
        $trimmed = trim($tool);
        if (!mb_check_encoding($trimmed, 'UTF-8') || $trimmed === '') {
            throw new InvalidArgumentException('Tool audit tool must not be empty or invalid.');
        }

        return mb_substr($trimmed, 0, self::TOOL_MAX_CODE_POINTS, 'UTF-8');
    }

    private static function normaliseNullable(?string $value, int $maxCodePoints): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);
        if (!mb_check_encoding($trimmed, 'UTF-8')) {
            return null;
        }

        $normalised = mb_substr($trimmed, 0, $maxCodePoints, 'UTF-8');

        return $normalised === '' ? null : $normalised;
    }
}
