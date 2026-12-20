<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Tool;

use App\Tool\SoapClientExecutor;
use App\Tool\ToolCommandException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SoapFault;

final class SoapClientExecutorTest extends TestCase
{
    public function testExecuteSendsCommandParamAndReturnsReply(): void
    {
        $client = new FakeSoapClient();
        $client->result = 'Character unstuck.';
        $executor = new SoapClientExecutor($client);

        $reply = $executor->execute('.unstuck Testname');

        self::assertSame('Character unstuck.', $reply);
        self::assertSame(
            [['name' => 'executeCommand', 'command' => '.unstuck Testname']],
            $client->calls,
        );
    }

    public function testSoapFaultIsMappedToScrubbedToolCommandException(): void
    {
        $client = new FakeSoapClient();
        $client->fault = new SoapFault('Server', 'fault echoing .unstuck Testname and the account name');
        $executor = new SoapClientExecutor($client);

        try {
            $executor->execute('.unstuck Testname');
            self::fail('Expected ToolCommandException.');
        } catch (ToolCommandException $exception) {
            self::assertSame('SOAP command failed.', $exception->getMessage());
            self::assertStringNotContainsString('Testname', $exception->getMessage());
            self::assertStringNotContainsString('fault echoing', $exception->getMessage());
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function commandsWithNewlines(): array
    {
        return [
            'newline' => [".unstuck Testname\n.server info"],
            'carriage return' => [".unstuck Testname\r.server info"],
            'crlf' => [".unstuck Testname\r\n.server info"],
        ];
    }

    #[DataProvider('commandsWithNewlines')]
    public function testCommandsWithCrOrLfAreRejectedBeforeTheCall(string $command): void
    {
        $client = new FakeSoapClient();
        $executor = new SoapClientExecutor($client);

        try {
            $executor->execute($command);
            self::fail('Expected ToolCommandException.');
        } catch (ToolCommandException $exception) {
            self::assertSame('SOAP command failed.', $exception->getMessage());
            self::assertStringNotContainsString('server info', $exception->getMessage());
        }

        self::assertSame([], $client->calls);
    }

    public function testFromEndpointBuildsExecutorWithoutConnecting(): void
    {
        $executor = SoapClientExecutor::fromEndpoint('http://127.0.0.1:1/', 'stub', 'stub');
        $anonymous = SoapClientExecutor::fromEndpoint('http://127.0.0.1:1/', null, null);

        $this->expectException(ToolCommandException::class);
        $executor->execute('.server info');
    }
}
