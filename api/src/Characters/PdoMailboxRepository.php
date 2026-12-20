<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Characters;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;

/**
 * PDO reads of mail and recoverable items from acore_characters.
 *
 * The mail query mirrors what the `.mail return` command accepts:
 * delivered, unexpired, player-to-player mail that is not already
 * marked returned (checked bit 0x02). Expired mail is left out
 * because the worldserver returns or deletes it on its own timer,
 * so the web tool would race that process.
 *
 * Item names come from the world database when its name is
 * configured and reachable on the same connection; otherwise the
 * rows still list by entry id.
 */
final class PdoMailboxRepository implements MailboxRepositoryInterface
{
    private const int LIST_LIMIT = 50;

    private const int CHECKED_RETURNED = 0x02;

    private const int MAIL_NORMAL = 0;

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $worldDatabase = '',
    ) {
    }

    public function listMail(int $characterGuid): array
    {
        $statement = $this->pdo->prepare(
            'SELECT m.id AS id, COALESCE(s.name, \'\') AS sender_name, m.subject AS subject,'
            . ' m.money AS money, m.deliver_time AS deliver_time,'
            . ' (SELECT COUNT(*) FROM mail_items mi WHERE mi.mail_id = m.id) AS attachment_count'
            . ' FROM mail m'
            . ' LEFT JOIN characters s ON s.guid = m.sender'
            . ' WHERE m.receiver = :receiver'
            . ' AND m.deliver_time <= :now_delivered'
            . ' AND m.expire_time > :now_expired'
            . ' AND m.messageType = :normal'
            . ' AND (m.checked & :returned) = 0'
            . ' ORDER BY m.deliver_time DESC, m.id DESC LIMIT ' . self::LIST_LIMIT,
        );
        // Native prepared statements reject one named parameter in two
        // places, so the clock is bound twice.
        $statement->bindValue('receiver', $characterGuid, PDO::PARAM_INT);
        $statement->bindValue('now_delivered', time(), PDO::PARAM_INT);
        $statement->bindValue('now_expired', time(), PDO::PARAM_INT);
        $statement->bindValue('normal', self::MAIL_NORMAL, PDO::PARAM_INT);
        $statement->bindValue('returned', self::CHECKED_RETURNED, PDO::PARAM_INT);
        $statement->execute();

        $mails = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $subject = is_string($row['subject'] ?? null) ? $row['subject'] : '';
            $mails[] = new MailboxMail(
                id: (int) $row['id'],
                senderName: is_string($row['sender_name'] ?? null) ? $row['sender_name'] : '',
                subject: mb_substr($subject, 0, 120, 'UTF-8'),
                money: (int) $row['money'],
                attachmentCount: (int) $row['attachment_count'],
                deliveredAt: self::timestamp((int) $row['deliver_time']),
            );
        }

        return $mails;
    }

    public function listRecoveryItems(int $characterGuid): array
    {
        $statement = $this->pdo->prepare(
            'SELECT Id AS id, ItemEntry AS item_entry, Count AS item_count, DeleteDate AS delete_date'
            . ' FROM recovery_item WHERE Guid = :owner'
            . ' ORDER BY Id DESC LIMIT ' . self::LIST_LIMIT,
        );
        $statement->bindValue('owner', $characterGuid, PDO::PARAM_INT);
        $statement->execute();

        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $names = $this->itemNames(array_values(array_map(static fn (array $row): int => (int) $row['item_entry'], $rows)));

        $items = [];
        foreach ($rows as $row) {
            $entry = (int) $row['item_entry'];
            $deleteDate = $row['delete_date'] === null ? null : (int) $row['delete_date'];
            $items[] = new RecoveryItem(
                id: (int) $row['id'],
                itemEntry: $entry,
                count: (int) $row['item_count'],
                deletedAt: $deleteDate === null ? null : self::timestamp($deleteDate),
                itemName: $names[$entry] ?? null,
            );
        }

        return $items;
    }

    /**
     * @param list<int> $entries
     *
     * @return array<int, string>
     */
    private function itemNames(array $entries): array
    {
        $entries = array_values(array_unique(array_filter($entries, static fn (int $entry): bool => $entry > 0)));
        if ($entries === [] || preg_match('/^[A-Za-z0-9_]+$/', $this->worldDatabase) !== 1) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($entries), '?'));

        try {
            $statement = $this->pdo->prepare(
                'SELECT entry, name FROM `' . $this->worldDatabase . '`.item_template WHERE entry IN (' . $placeholders . ')',
            );
            $statement->execute($entries);
        } catch (PDOException) {
            return [];
        }

        $names = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $names[(int) $row['entry']] = is_string($row['name'] ?? null) ? $row['name'] : '';
        }

        return $names;
    }

    private static function timestamp(int $unixTime): DateTimeImmutable
    {
        return (new DateTimeImmutable('@' . $unixTime))->setTimezone(new DateTimeZone('UTC'));
    }
}
