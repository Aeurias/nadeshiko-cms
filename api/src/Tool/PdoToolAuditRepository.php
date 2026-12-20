<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tool;

use App\Database\PdoValueMapping;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use UnexpectedValueException;

/**
 * PDO persistence for tool_audit in wow_cms.
 *
 * Prepared statements only, one query per method. Datetimes are
 * stored as UTC 'Y-m-d H:i:s' strings, matching the DATETIME
 * columns in database/010_tool_audit.sql. There is no foreign
 * key to acore_auth: that lives in a separate database, so
 * actor_account_id is a plain copied value.
 */
final class PdoToolAuditRepository implements ToolAuditRepositoryInterface, ToolAuditPurgerInterface
{
    use PdoValueMapping;

    private const TOOL_MAX_CODE_POINTS = 32;
    private const CHARACTER_NAME_MAX_CODE_POINTS = 12;
    private const ERROR_CLASS_MAX_CODE_POINTS = 64;
    private const MAX_LIST_LIMIT = 200;

    public function __construct(
        private readonly PDO $pdo,
    ) {
    }

    public function record(
        int $actorAccountId,
        string $tool,
        ?string $characterName,
        ?int $itemId,
        bool $success,
        ?string $errorClass,
        DateTimeImmutable $createdAt,
    ): int {
        if ($actorAccountId < 1) {
            throw new InvalidArgumentException('Tool audit actor account id must be positive.');
        }

        if ($itemId !== null && $itemId < 1) {
            throw new InvalidArgumentException('Tool audit item id must be positive when set.');
        }

        $statement = $this->pdo->prepare(
            'INSERT INTO tool_audit'
            . ' (actor_account_id, tool, character_name, item_id, success, error_class, created_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?)',
        );
        $statement->bindValue(1, $actorAccountId, PDO::PARAM_INT);
        $statement->bindValue(2, self::normaliseTool($tool), PDO::PARAM_STR);
        self::bindNullableString(
            $statement,
            3,
            self::normaliseNullable($characterName, self::CHARACTER_NAME_MAX_CODE_POINTS),
        );
        self::bindNullableInt($statement, 4, $itemId);
        $statement->bindValue(5, $success ? 1 : 0, PDO::PARAM_INT);
        self::bindNullableString(
            $statement,
            6,
            self::normaliseNullable($errorClass, self::ERROR_CLASS_MAX_CODE_POINTS),
        );
        $statement->bindValue(7, self::formatUtc($createdAt), PDO::PARAM_STR);
        $statement->execute();

        $id = $this->pdo->lastInsertId();
        if ($id === false) {
            throw new RuntimeException('Tool audit record did not return an id.');
        }

        return (int) $id;
    }

    public function anonymizeForActor(int $actorId): int
    {
        $statement = $this->pdo->prepare(
            'UPDATE tool_audit SET actor_account_id = 0, character_name = NULL WHERE actor_account_id = ?',
        );
        $statement->bindValue(1, $actorId, PDO::PARAM_INT);
        $statement->execute();

        return $statement->rowCount();
    }

    public function purgeBefore(DateTimeImmutable $cutoff): int
    {
        $statement = $this->pdo->prepare('DELETE FROM tool_audit WHERE created_at < ?');
        $statement->bindValue(1, self::formatUtc($cutoff), PDO::PARAM_STR);
        $statement->execute();

        return $statement->rowCount();
    }

    public function listForActor(int $actorId, int $limit = 50): array
    {
        if ($limit < 1 || $limit > self::MAX_LIST_LIMIT) {
            throw new InvalidArgumentException('Tool audit listing limit must be between 1 and 200.');
        }

        $statement = $this->pdo->prepare(
            'SELECT id, actor_account_id, tool, character_name, item_id, success, error_class, created_at'
            . ' FROM tool_audit'
            . ' WHERE actor_account_id = ?'
            . ' ORDER BY created_at DESC, id DESC LIMIT ?',
        );
        $statement->bindValue(1, $actorId, PDO::PARAM_INT);
        $statement->bindValue(2, $limit, PDO::PARAM_INT);
        $statement->execute();

        $records = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $records[] = self::recordFromRow($row);
        }

        return $records;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function recordFromRow(array $row): ToolAuditRecord
    {
        return new ToolAuditRecord(
            id: self::rowInt($row, 'id'),
            actorAccountId: self::rowInt($row, 'actor_account_id'),
            tool: self::rowString($row, 'tool'),
            characterName: self::rowNullableString($row, 'character_name'),
            itemId: self::rowNullableInt($row, 'item_id'),
            success: self::rowBool($row, 'success'),
            errorClass: self::rowNullableString($row, 'error_class'),
            createdAt: self::parseUtc(self::rowString($row, 'created_at')),
        );
    }

    private static function normaliseTool(string $tool): string
    {
        $trimmed = trim($tool);
        if (!mb_check_encoding($trimmed, 'UTF-8') || $trimmed === '') {
            throw new InvalidArgumentException('Tool audit tool must not be empty or invalid.');
        }

        return mb_substr($trimmed, 0, self::TOOL_MAX_CODE_POINTS);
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

        $normalised = mb_substr($trimmed, 0, $maxCodePoints);

        return $normalised === '' ? null : $normalised;
    }

    protected static function rowContext(): string
    {
        return 'tool audit column';
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function rowBool(array $row, string $key): bool
    {
        $value = $row[$key] ?? null;
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_string($value)) {
            return (int) $value !== 0;
        }

        throw new UnexpectedValueException(
            'Expected a boolean value for ' . self::rowContext() . ' ' . $key . '.',
        );
    }
}
