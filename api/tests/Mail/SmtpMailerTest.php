<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Mail;

use App\Mail\MailDeliveryException;
use App\Mail\OutgoingEmail;
use App\Mail\SmtpMailer;
use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Throwable;

/**
 * Symfony 8 removed the Transport\InMemoryTransport test double, so
 * captured messages are asserted through the CapturingTransport fake
 * at the bottom of this file instead.
 */
final class SmtpMailerTest extends TestCase
{
    public function testSendDeliversFromToSubjectTextHtmlAndReplyTo(): void
    {
        $transport = new CapturingTransport();
        $mailer = new SmtpMailer($transport, 'sender@example.com', '  Nadeshiko Sender  ');

        $mailer->send(new OutgoingEmail(
            to: 'player@example.com',
            subject: 'Verify your email address',
            textBody: "Verify:\nhttps://example.com/verify?token=abc123",
            htmlBody: '<p>Verify</p>',
            replyTo: 'support@example.com',
        ));

        self::assertCount(1, $transport->messages);
        $message = $transport->messages[0];
        self::assertInstanceOf(Email::class, $message);

        $from = $message->getFrom()[0] ?? null;
        self::assertInstanceOf(Address::class, $from);
        self::assertSame('sender@example.com', $from->getAddress());
        self::assertSame('Nadeshiko Sender', $from->getName());

        $to = $message->getTo()[0] ?? null;
        self::assertInstanceOf(Address::class, $to);
        self::assertSame('player@example.com', $to->getAddress());

        $replyTo = $message->getReplyTo()[0] ?? null;
        self::assertInstanceOf(Address::class, $replyTo);
        self::assertSame('support@example.com', $replyTo->getAddress());

        self::assertSame('Verify your email address', $message->getSubject());
        self::assertSame("Verify:\nhttps://example.com/verify?token=abc123", $message->getTextBody());
        self::assertSame('<p>Verify</p>', $message->getHtmlBody());
    }

    public function testSendTextOnlyHasNoHtmlBody(): void
    {
        $transport = new CapturingTransport();
        $mailer = new SmtpMailer($transport, 'sender@example.com');

        $mailer->send(new OutgoingEmail('player@example.com', 'Subject', 'Plain body'));

        self::assertCount(1, $transport->messages);
        $message = $transport->messages[0];
        self::assertInstanceOf(Email::class, $message);
        self::assertSame('Plain body', $message->getTextBody());
        self::assertNull($message->getHtmlBody());
    }

    public function testConstructorRejectsInvalidFromAddressWithoutLeakingValue(): void
    {
        try {
            new SmtpMailer(new CapturingTransport(), 'not an email');
            self::fail('Expected InvalidArgumentException for an invalid from address.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('From address is invalid.', $exception->getMessage());
            self::assertStringNotContainsString('not an email', $exception->getMessage());
        }
    }

    public function testConstructorRejectsEmptyFromAddress(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SmtpMailer(new CapturingTransport(), '');
    }

    public function testConstructorTreatsWhitespaceOnlyFromNameAsEmpty(): void
    {
        $transport = new CapturingTransport();
        $mailer = new SmtpMailer($transport, 'sender@example.com', '   ');

        $mailer->send(new OutgoingEmail('player@example.com', 'Subject', 'Body'));

        $message = $transport->messages[0];
        self::assertInstanceOf(Email::class, $message);
        $from = $message->getFrom()[0] ?? null;
        self::assertInstanceOf(Address::class, $from);
        self::assertSame('', $from->getName());
    }

    public function testConstructorRejectsLineBreaksInFromNameWithoutLeakingValue(): void
    {
        try {
            new SmtpMailer(
                new CapturingTransport(),
                'sender@example.com',
                "Evil\r\nBcc: victim@example.com",
            );
            self::fail('Expected InvalidArgumentException for a from name with line breaks.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('From name must not contain line breaks.', $exception->getMessage());
            self::assertStringNotContainsString('victim@example.com', $exception->getMessage());
            self::assertStringNotContainsString('Evil', $exception->getMessage());
        }
    }

    public function testSendScrubsTransportExceptionToFixedMessage(): void
    {
        $transport = new class () implements TransportInterface {
            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                throw new TransportException('550 5.7.1 secret server text for player@example.com');
            }

            public function __toString(): string
            {
                return 'throwing';
            }
        };
        $mailer = new SmtpMailer($transport, 'sender@example.com');

        try {
            $mailer->send(new OutgoingEmail('player@example.com', 'Subject', 'Body'));
            self::fail('Expected MailDeliveryException from a failing transport.');
        } catch (MailDeliveryException $exception) {
            self::assertSame('SMTP delivery failed.', $exception->getMessage());
            self::assertStringNotContainsString('secret server text', $exception->getMessage());
            self::assertStringNotContainsString('player@example.com', $exception->getMessage());
            self::assertNull($exception->getPrevious());
        }
    }

    public function testSendScrubsGenericThrowableFromTransport(): void
    {
        $transport = new class (new RuntimeException('socket exploded with secret detail')) implements TransportInterface {
            public function __construct(private readonly Throwable $failure)
            {
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                throw $this->failure;
            }

            public function __toString(): string
            {
                return 'throwing';
            }
        };
        $mailer = new SmtpMailer($transport, 'sender@example.com');

        try {
            $mailer->send(new OutgoingEmail('player@example.com', 'Subject', 'Body'));
            self::fail('Expected MailDeliveryException from a failing transport.');
        } catch (MailDeliveryException $exception) {
            self::assertSame('SMTP delivery failed.', $exception->getMessage());
            self::assertStringNotContainsString('socket exploded', $exception->getMessage());
            self::assertNull($exception->getPrevious());
        }
    }

    public function testBuildDsnTlsRequiresStartTls(): void
    {
        self::assertSame(
            'smtp://user:pass@smtp.example.com:587?timeout=15&require_tls=1',
            SmtpMailer::buildDsn('smtp.example.com', 587, 'tls', 'user', 'pass'),
        );
    }

    public function testTlsDsnReachesSymfonyAsARegularRequirement(): void
    {
        $transport = Transport::fromDsn(
            SmtpMailer::buildDsn('smtp.example.com', 587, 'tls', 'user', 'pass'),
        );

        self::assertInstanceOf(EsmtpTransport::class, $transport);
        self::assertTrue($transport->isTlsRequired());
    }

    public function testBuildDsnSslUsesSmtpsSchemeWithoutQuery(): void
    {
        self::assertSame(
            'smtps://user:pass@smtp.example.com:465?timeout=15',
            SmtpMailer::buildDsn('smtp.example.com', 465, 'ssl', 'user', 'pass'),
        );
    }

    public function testBuildDsnNoneUsesSmtpSchemeWithoutQuery(): void
    {
        self::assertSame(
            'smtp://user:pass@smtp.example.com:25?timeout=15',
            SmtpMailer::buildDsn('smtp.example.com', 25, 'none', 'user', 'pass'),
        );
    }

    public function testBuildDsnUrlEncodesUsernameAndPassword(): void
    {
        self::assertSame(
            'smtp://user%40example.com:p%40ss%3Aword%2Fwith%3Fx@smtp.example.com:587?timeout=15&require_tls=1',
            SmtpMailer::buildDsn('smtp.example.com', 587, 'tls', 'user@example.com', 'p@ss:word/with?x'),
        );
    }

    public function testBuildDsnOmitsUserinfoWhenUsernameEmpty(): void
    {
        $dsn = SmtpMailer::buildDsn('smtp.example.com', 25, 'none', '', 'secret-password');

        self::assertSame('smtp://smtp.example.com:25?timeout=15', $dsn);
        self::assertStringNotContainsString('secret-password', $dsn);
        self::assertStringNotContainsString('@', $dsn);
    }

    public function testBuildDsnIncludesUsernameWithoutPassword(): void
    {
        self::assertSame(
            'smtp://user@smtp.example.com:587?timeout=15&require_tls=1',
            SmtpMailer::buildDsn('smtp.example.com', 587, 'tls', 'user', ''),
        );
    }

    public function testBuildDsnNormalisesEncryptionCaseAndWhitespace(): void
    {
        self::assertSame(
            'smtp://smtp.example.com:587?timeout=15&require_tls=1',
            SmtpMailer::buildDsn('smtp.example.com', 587, ' TLS ', '', ''),
        );
        self::assertSame(
            'smtps://smtp.example.com:465?timeout=15',
            SmtpMailer::buildDsn('smtp.example.com', 465, 'SSL', '', ''),
        );
    }

    public function testBuildDsnRejectsUnknownEncryptionWithoutLeakingValue(): void
    {
        try {
            SmtpMailer::buildDsn('smtp.example.com', 587, 'carrier-pigeon', 'user', 'pass');
            self::fail('Expected InvalidArgumentException for unknown encryption.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('SMTP encryption is invalid.', $exception->getMessage());
            self::assertStringNotContainsString('carrier-pigeon', $exception->getMessage());
        }
    }

    public function testFromConfigRejectsEmptyHost(): void
    {
        try {
            SmtpMailer::fromConfig($this->envFrom([]));
            self::fail('Expected InvalidArgumentException for an empty SMTP host.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('SMTP host must not be empty.', $exception->getMessage());
        }
    }

    public function testFromConfigDefaultsTlsPortFromAddressAndTrimsFromName(): void
    {
        $mailer = SmtpMailer::fromConfig($this->envFrom([
            'MAIL_SMTP_HOST' => 'smtp.example.com',
            'MAIL_FROM_NAME' => '  Nadeshiko Mail  ',
        ]));

        self::assertSame(587, $this->transportPort($mailer));
        self::assertSame('hello@example.com', $this->mailerProperty($mailer, 'fromAddress'));
        self::assertSame('Nadeshiko Mail', $this->mailerProperty($mailer, 'fromName'));
    }

    public function testFromConfigDefaultsPortByEncryption(): void
    {
        foreach (['ssl' => 465, 'none' => 25, 'tls' => 587] as $encryption => $expectedPort) {
            $mailer = SmtpMailer::fromConfig($this->envFrom([
                'MAIL_SMTP_HOST' => 'smtp.example.com',
                'MAIL_SMTP_ENCRYPTION' => $encryption,
            ]));

            self::assertSame(
                $expectedPort,
                $this->transportPort($mailer),
                'Default port for encryption ' . $encryption,
            );
        }
    }

    public function testFromConfigUsesExplicitPort(): void
    {
        $mailer = SmtpMailer::fromConfig($this->envFrom([
            'MAIL_SMTP_HOST' => 'smtp.example.com',
            'MAIL_SMTP_PORT' => '2525',
            'MAIL_SMTP_ENCRYPTION' => 'none',
        ]));

        self::assertSame(2525, $this->transportPort($mailer));
    }

    public function testFromConfigRejectsInvalidPortWithoutLeakingValue(): void
    {
        try {
            SmtpMailer::fromConfig($this->envFrom([
                'MAIL_SMTP_HOST' => 'smtp.example.com',
                'MAIL_SMTP_PORT' => 'not-a-port',
            ]));
            self::fail('Expected InvalidArgumentException for an invalid SMTP port.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('SMTP port is invalid.', $exception->getMessage());
            self::assertStringNotContainsString('not-a-port', $exception->getMessage());
        }
    }

    public function testFromConfigRejectsUnknownEncryptionWithoutLeakingValue(): void
    {
        try {
            SmtpMailer::fromConfig($this->envFrom([
                'MAIL_SMTP_HOST' => 'smtp.example.com',
                'MAIL_SMTP_ENCRYPTION' => 'carrier-pigeon',
            ]));
            self::fail('Expected InvalidArgumentException for unknown encryption.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('SMTP encryption is invalid.', $exception->getMessage());
            self::assertStringNotContainsString('carrier-pigeon', $exception->getMessage());
        }
    }

    /**
     * @param array<string, string> $values
     *
     * @return Closure(string): string
     */
    private function envFrom(array $values): Closure
    {
        return static fn (string $key): string => $values[$key] ?? '';
    }

    private function mailerProperty(SmtpMailer $mailer, string $name): mixed
    {
        return (new ReflectionProperty($mailer, $name))->getValue($mailer);
    }

    private function transportPort(SmtpMailer $mailer): int
    {
        $transport = $this->mailerProperty($mailer, 'transport');
        self::assertInstanceOf(TransportInterface::class, $transport);
        self::assertInstanceOf(EsmtpTransport::class, $transport);

        $stream = $transport->getStream();
        self::assertInstanceOf(SocketStream::class, $stream);

        return $stream->getPort();
    }
}

/**
 * Captures every message handed to send() so tests can inspect the
 * Symfony Email that SmtpMailer built.
 */
final class CapturingTransport implements TransportInterface
{
    /**
     * @var list<RawMessage>
     */
    public array $messages = [];

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        $this->messages[] = $message;

        return null;
    }

    public function __toString(): string
    {
        return 'capturing';
    }
}
