<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Characters;

use App\Characters\PdoMailboxRepository;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * SQLite coverage for the portable mail and recovery queries.
 *
 * The mailbox tables are created by hand in the shape the
 * AzerothCore schema uses for the selected columns.
 */
final class PdoMailboxRepositoryTest extends TestCase
{
    public function testListMailKeepsOnlyReturnableDeliveredPlayerMail(): void
    {
        $pdo = $this->sqlitePdo();
        $this->createSchema($pdo);
        $repository = new PdoMailboxRepository($pdo);

        $now = time();
        $this->insertCharacter($pdo, guid: 7, name: 'Owner');
        $this->insertCharacter($pdo, guid: 8, name: 'Sender');
        $this->insertMail($pdo, id: 1, receiver: 7, sender: 8, subject: 'Keep me', deliverTime: $now - 60, expireTime: $now + 3600, checked: 0);
        $this->insertMail($pdo, id: 2, receiver: 7, sender: 8, subject: 'Undelivered', deliverTime: $now + 3600, expireTime: $now + 7200, checked: 0);
        $this->insertMail($pdo, id: 3, receiver: 7, sender: 8, subject: 'Expired', deliverTime: $now - 7200, expireTime: $now - 60, checked: 0);
        $this->insertMail($pdo, id: 4, receiver: 7, sender: 8, subject: 'Returned before', deliverTime: $now - 60, expireTime: $now + 3600, checked: 0x02);
        $this->insertMail($pdo, id: 5, receiver: 7, sender: 0, subject: 'System mail', deliverTime: $now - 60, expireTime: $now + 3600, checked: 0, messageType: 3);
        $this->insertMail($pdo, id: 6, receiver: 9, sender: 8, subject: 'Someone else', deliverTime: $now - 60, expireTime: $now + 3600, checked: 0);
        $this->insertMailItem($pdo, mailId: 1, itemGuid: 100);
        $this->insertMailItem($pdo, mailId: 1, itemGuid: 101);

        $mails = $repository->listMail(7);

        self::assertCount(1, $mails);
        self::assertSame(1, $mails[0]->id);
        self::assertSame('Keep me', $mails[0]->subject);
        self::assertSame('Sender', $mails[0]->senderName);
        self::assertSame(2, $mails[0]->attachmentCount);
        self::assertSame('UTC', $mails[0]->deliveredAt->getTimezone()->getName());
    }

    public function testListMailCapsLongSubjectsAndOrdersNewestFirst(): void
    {
        $pdo = $this->sqlitePdo();
        $this->createSchema($pdo);
        $repository = new PdoMailboxRepository($pdo);

        $now = time();
        $this->insertCharacter($pdo, guid: 7, name: 'Owner');
        $this->insertMail($pdo, id: 1, receiver: 7, sender: 7, subject: 'older', deliverTime: $now - 120, expireTime: $now + 3600, checked: 0);
        $this->insertMail($pdo, id: 2, receiver: 7, sender: 7, subject: str_repeat('x', 300), deliverTime: $now - 60, expireTime: $now + 3600, checked: 0);

        $mails = $repository->listMail(7);

        self::assertSame([2, 1], array_map(static fn ($mail): int => $mail->id, $mails));
        self::assertSame(120, mb_strlen($mails[0]->subject));
    }

    public function testListRecoveryItemsReadsTheRecoveryTable(): void
    {
        $pdo = $this->sqlitePdo();
        $this->createSchema($pdo);
        $repository = new PdoMailboxRepository($pdo);

        $this->insertRecoveryItem($pdo, id: 3, guid: 7, itemEntry: 1234, count: 1, deleteDate: 1765900000);
        $this->insertRecoveryItem($pdo, id: 5, guid: 7, itemEntry: 5678, count: 3, deleteDate: null);
        $this->insertRecoveryItem($pdo, id: 9, guid: 9, itemEntry: 1234, count: 1, deleteDate: 1765900000);

        $items = $repository->listRecoveryItems(7);

        self::assertCount(2, $items);
        self::assertSame(5, $items[0]->id);
        self::assertSame(5678, $items[0]->itemEntry);
        self::assertSame(3, $items[0]->count);
        self::assertNull($items[0]->deletedAt);
        self::assertNull($items[0]->itemName);
        self::assertSame(3, $items[1]->id);
        self::assertNotNull($items[1]->deletedAt);
    }

    private function sqlitePdo(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        return $pdo;
    }

    private function createSchema(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE characters (guid INTEGER PRIMARY KEY, name TEXT NOT NULL)');
        $pdo->exec(
            'CREATE TABLE mail ('
            . ' id INTEGER PRIMARY KEY, messageType INTEGER NOT NULL DEFAULT 0,'
            . ' sender INTEGER NOT NULL, receiver INTEGER NOT NULL,'
            . ' subject TEXT NOT NULL, money INTEGER NOT NULL DEFAULT 0,'
            . ' expire_time INTEGER NOT NULL, deliver_time INTEGER NOT NULL,'
            . ' checked INTEGER NOT NULL DEFAULT 0'
            . ')',
        );
        $pdo->exec('CREATE TABLE mail_items (mail_id INTEGER NOT NULL, item_guid INTEGER PRIMARY KEY)');
        $pdo->exec(
            'CREATE TABLE recovery_item ('
            . ' Id INTEGER PRIMARY KEY AUTOINCREMENT, Guid INTEGER NOT NULL,'
            . ' ItemEntry INTEGER NOT NULL, Count INTEGER NOT NULL, DeleteDate INTEGER NULL'
            . ')',
        );
    }

    private function insertCharacter(PDO $pdo, int $guid, string $name): void
    {
        $statement = $pdo->prepare('INSERT INTO characters (guid, name) VALUES (?, ?)');
        $statement->execute([$guid, $name]);
    }

    private function insertMail(
        PDO $pdo,
        int $id,
        int $receiver,
        int $sender,
        string $subject,
        int $deliverTime,
        int $expireTime,
        int $checked,
        int $messageType = 0,
    ): void {
        $statement = $pdo->prepare(
            'INSERT INTO mail (id, messageType, sender, receiver, subject, expire_time, deliver_time, checked)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        );
        $statement->execute([$id, $messageType, $sender, $receiver, $subject, $expireTime, $deliverTime, $checked]);
    }

    private function insertMailItem(PDO $pdo, int $mailId, int $itemGuid): void
    {
        $statement = $pdo->prepare('INSERT INTO mail_items (mail_id, item_guid) VALUES (?, ?)');
        $statement->execute([$mailId, $itemGuid]);
    }

    private function insertRecoveryItem(PDO $pdo, int $id, int $guid, int $itemEntry, int $count, ?int $deleteDate): void
    {
        $statement = $pdo->prepare(
            'INSERT INTO recovery_item (Id, Guid, ItemEntry, Count, DeleteDate) VALUES (?, ?, ?, ?, ?)',
        );
        $statement->execute([$id, $guid, $itemEntry, $count, $deleteDate]);
    }
}
