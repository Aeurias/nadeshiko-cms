<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Mail;

use App\Mail\OutgoingEmail;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class OutgoingEmailTest extends TestCase
{
    public function testValidEmailStoresAllFields(): void
    {
        $email = new OutgoingEmail(
            to: 'player@example.com',
            subject: 'Verify your email',
            textBody: "Verify:\nhttps://example.com/auth/verify-email?token=abc",
            htmlBody: '<p>Verify</p>',
            replyTo: 'support@example.com',
        );

        self::assertSame('player@example.com', $email->to);
        self::assertSame('Verify your email', $email->subject);
        self::assertSame("Verify:\nhttps://example.com/auth/verify-email?token=abc", $email->textBody);
        self::assertSame('<p>Verify</p>', $email->htmlBody);
        self::assertSame('support@example.com', $email->replyTo);
    }

    public function testOptionalFieldsDefaultToNull(): void
    {
        $email = new OutgoingEmail('player@example.com', 'Hello', 'Body text');

        self::assertNull($email->htmlBody);
        self::assertNull($email->replyTo);
    }

    public function testEmptyRecipientIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new OutgoingEmail('', 'Subject', 'Body');
    }

    public function testWhitespaceOnlyRecipientIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new OutgoingEmail("  \t ", 'Subject', 'Body');
    }

    public function testMalformedRecipientIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new OutgoingEmail('not-an-email', 'Subject', 'Body');
    }

    public function testEmptySubjectIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new OutgoingEmail('player@example.com', '', 'Body');
    }

    public function testWhitespaceOnlySubjectIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new OutgoingEmail('player@example.com', '   ', 'Body');
    }

    public function testSubjectWithLineBreakIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new OutgoingEmail('player@example.com', "Hello\nBcc: victim@example.com", 'Body');
    }

    public function testEmptyTextBodyIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new OutgoingEmail('player@example.com', 'Subject', '');
    }

    public function testWhitespaceOnlyTextBodyIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new OutgoingEmail('player@example.com', 'Subject', "  \n\t ");
    }

    public function testEmptyHtmlBodyIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new OutgoingEmail('player@example.com', 'Subject', 'Body', htmlBody: '');
    }

    public function testMalformedReplyToIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new OutgoingEmail('player@example.com', 'Subject', 'Body', replyTo: 'not-an-email');
    }

    public function testEmptyReplyToIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new OutgoingEmail('player@example.com', 'Subject', 'Body', replyTo: '');
    }

    public function testExceptionMessagesNeverContainBodyContent(): void
    {
        try {
            new OutgoingEmail(
                'not-an-email',
                'Subject',
                'SECRET-BODY-CONTENT',
                htmlBody: '<p>SECRET-HTML-CONTENT</p>',
            );
            self::fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringNotContainsString('SECRET-BODY-CONTENT', $exception->getMessage());
            self::assertStringNotContainsString('SECRET-HTML-CONTENT', $exception->getMessage());
            self::assertStringNotContainsString('not-an-email', $exception->getMessage());
        }
    }
}
