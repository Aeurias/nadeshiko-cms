<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Mail;

use App\Mail\LogMailer;
use App\Mail\MailDeliveryException;
use App\Mail\OutgoingEmail;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class LogMailerTest extends TestCase
{
    private string $tempDir;

    private string|false $savedAppEnv = false;

    protected function setUp(): void
    {
        $this->savedAppEnv = getenv('APP_ENV');
        $this->tempDir = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'nadeshiko-mail-tests-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->tempDir, 0777, true));
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
        if ($this->savedAppEnv === false) {
            putenv('APP_ENV');
        } else {
            putenv('APP_ENV=' . $this->savedAppEnv);
        }
        $this->savedAppEnv = false;
        parent::tearDown();
    }

    public function testSendWritesParseableJsonLineAndCreatesParentDirectory(): void
    {
        $logPath = $this->tempDir . DIRECTORY_SEPARATOR . 'nested' . DIRECTORY_SEPARATOR . 'deeper'
            . DIRECTORY_SEPARATOR . 'mail.log';
        $mailer = new LogMailer($logPath, fn (): DateTimeImmutable => $this->fixedNow());
        $email = new OutgoingEmail(
            to: 'player@example.com',
            subject: 'Reset your password',
            textBody: "Reset:\nhttps://example.com/auth/password/reset?token=abc123",
            htmlBody: '<p>Reset</p>',
            replyTo: 'support@example.com',
        );

        $mailer->send($email);

        self::assertTrue(is_dir(dirname($logPath)));
        $lines = $this->logLines($logPath);
        self::assertCount(1, $lines);

        $record = $this->decodeLine($lines[0]);
        self::assertSame('2026-12-15T12:00:00+00:00', $record['timestamp']);
        self::assertSame('player@example.com', $record['to']);
        self::assertSame('Reset your password', $record['subject']);
        self::assertSame('support@example.com', $record['reply_to']);
        self::assertSame("Reset:\nhttps://example.com/auth/password/reset?token=abc123", $record['text_body']);
        self::assertSame('<p>Reset</p>', $record['html_body']);
        self::assertSame(hash('sha256', $email->textBody), $record['text_body_sha256']);
        self::assertSame(hash('sha256', '<p>Reset</p>'), $record['html_body_sha256']);
    }

    public function testSendAppendsOneJsonLinePerMessageWithNullOptionals(): void
    {
        $logPath = $this->tempDir . DIRECTORY_SEPARATOR . 'mail.log';
        $mailer = new LogMailer($logPath, fn (): DateTimeImmutable => $this->fixedNow());

        $mailer->send(new OutgoingEmail('one@example.com', 'One', 'First body'));
        $mailer->send(new OutgoingEmail('two@example.com', 'Two', 'Second body'));

        $lines = $this->logLines($logPath);
        self::assertCount(2, $lines);

        $second = $this->decodeLine($lines[1]);
        self::assertSame('two@example.com', $second['to']);
        self::assertSame('Second body', $second['text_body']);
        self::assertNull($second['reply_to']);
        self::assertNull($second['html_body']);
        self::assertNull($second['html_body_sha256']);
        self::assertSame(hash('sha256', 'Second body'), $second['text_body_sha256']);
    }

    public function testSendThrowsMailDeliveryExceptionWhenLogPathIsADirectory(): void
    {
        $mailer = new LogMailer($this->tempDir);

        $this->expectException(MailDeliveryException::class);

        $mailer->send(new OutgoingEmail('player@example.com', 'Subject', 'Body'));
    }

    public function testConstructorRejectsEmptyPath(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new LogMailer('');
    }

    public function testConstructorRejectsWhitespaceOnlyPath(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new LogMailer('   ');
    }

    public function testConstructorRefusesProductionEnvironment(): void
    {
        putenv('APP_ENV=production');

        try {
            new LogMailer($this->tempDir . DIRECTORY_SEPARATOR . 'mail.log');
            self::fail('Expected InvalidArgumentException in production.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringNotContainsString($this->tempDir, $exception->getMessage());
        }
    }

    public function testConstructorAllowsProductionWhenExplicitlyOverridden(): void
    {
        putenv('APP_ENV=production');

        $mailer = new LogMailer(
            $this->tempDir . DIRECTORY_SEPARATOR . 'mail.log',
            allowForAnyEnvironment: true,
        );

        $mailer->send(new OutgoingEmail('player@example.com', 'Subject', 'Body'));

        self::assertFileExists($this->tempDir . DIRECTORY_SEPARATOR . 'mail.log');
    }

    public function testConstructorAllowsLocalEnvironment(): void
    {
        putenv('APP_ENV=local');

        $mailer = new LogMailer($this->tempDir . DIRECTORY_SEPARATOR . 'mail.log');

        $mailer->send(new OutgoingEmail('player@example.com', 'Subject', 'Body'));

        self::assertFileExists($this->tempDir . DIRECTORY_SEPARATOR . 'mail.log');
    }

    private function fixedNow(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-15T12:00:00+00:00');
    }

    /**
     * @return list<string>
     */
    private function logLines(string $logPath): array
    {
        $contents = file_get_contents($logPath);
        self::assertIsString($contents);

        return explode("\n", trim($contents));
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeLine(string $line): array
    {
        $decoded = json_decode($line, true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $entries = scandir($path);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $child = $path . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($child)) {
                $this->removeDirectory($child);
            } else {
                unlink($child);
            }
        }

        rmdir($path);
    }
}
