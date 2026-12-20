<?php
// Copyright (c) 2026 Nadeshiko
// Licensed under the EUPL.
// SPDX-License-Identifier: EUPL-1.2
//
// Local development stub for the AzerothCore SOAP service.
// All replies below are stub data, not real server output.
// Every command received is appended to the log file.

declare(strict_types=1);

final class AcStub
{
    /** @var array<string, string> Exact commands, matched case-insensitively. */
    private const REPLIES = [
        // Stub data: a plausible `.server info` reply.
        '.server info' => "AzerothCore (stub)\n"
            . "World: nadeshiko-world\n"
            . "Uptime: 2d 4h 12m\n"
            . "Connections: 17\n"
            . "Accounts: 128\n"
            . "Characters: 342",
        '.character unstuck' => 'Character unstuck: player teleported to home location.',
        'unstuck' => 'Character unstuck: player teleported to home location.',
        '.send mail' => 'Mail sent successfully.',
        'mail send' => 'Mail sent successfully.',
        'item restore' => 'Item restored successfully.',
        '.item restore' => 'Item restored successfully.',
        '.character restore' => 'Character restored successfully.',
        '.character dump' => 'Character dumped successfully.',
        'character dump' => 'Character dumped successfully.',
    ];

    /** @var array<string, string> Command prefixes, longest first. */
    private const PREFIX_REPLIES = [
        'account create' => 'Account created.',
        '.character dump' => 'Character dumped successfully.',
        '.pdump write' => 'Character dump written successfully.',
        '.character unstuck' => 'Character unstuck: player teleported to home location.',
        '.unstuck' => 'Character unstuck: player teleported to home location.',
        '.character restore' => 'Character restored successfully.',
        '.item restore' => 'Item restored successfully.',
        '.send mail' => 'Mail sent successfully.',
    ];

    public function executeCommand(string $command): string
    {
        $this->logCommand($command);

        $normalised = strtolower(trim($command));
        if (isset(self::REPLIES[$normalised])) {
            return self::REPLIES[$normalised];
        }
        foreach (self::PREFIX_REPLIES as $prefix => $reply) {
            if (str_starts_with($normalised, $prefix)) {
                return $reply;
            }
        }
        return 'Unknown command (soap-stub).';
    }

    private function logCommand(string $command): void
    {
        $logFile = getenv('SOAP_STUB_LOG') ?: '/var/log/soap-stub/commands.log';
        $line = gmdate('Y-m-d H:i:s') . 'Z ' . str_replace(["\r", "\n"], ' ', $command) . PHP_EOL;
        $directory = dirname($logFile);
        if (!is_dir($directory)) {
            mkdir($directory, 0775, true);
        }
        if (file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX) === false) {
            error_log('soap-stub: could not write to ' . $logFile);
        }
    }
}

// Non-WSDL mode: no .wsdl file is needed. The `uri` is the
// service name clients use, here `urn:AC` as AzerothCore does.
$server = new SoapServer(null, ['uri' => 'urn:AC']);
$server->setClass(AcStub::class);
$server->handle();
