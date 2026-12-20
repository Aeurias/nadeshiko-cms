<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tool;

use ErrorException;
use SoapClient;
use SoapFault;
use SoapParam;
use Throwable;

/**
 * SoapCommandExecutorInterface over a plain SoapClient call to
 * the worldserver `executeCommand` operation.
 *
 * The client is built without a WSDL file, matching the
 * AzerothCore SOAP service: location is the endpoint, the uri
 * is 'urn:AC', and login and password are set only when the
 * caller supplied a non-empty value for each.
 *
 * Commands containing CR or LF are rejected before any call:
 * the gateway templates never contain them, and a newline in a
 * command string would mean input escaped its template slot.
 * Every SoapFault becomes a ToolCommandException with the
 * fixed message, because a fault can echo the command text.
 */
final class SoapClientExecutor implements SoapCommandExecutorInterface
{
    public function __construct(
        private readonly SoapClient $client,
    ) {
    }

    public static function fromEndpoint(string $endpoint, ?string $username, ?string $password): self
    {
        $options = [
            'location' => $endpoint,
            'uri' => 'urn:AC',
            'soap_version' => SOAP_1_1,
            // Bound the call: without these the client waits on the
            // 60-second default socket timeout, holding an FPM worker.
            'connection_timeout' => 10,
            'stream_context' => stream_context_create([
                'http' => ['timeout' => 20],
            ]),
        ];
        if ($username !== null && $username !== '') {
            $options['login'] = $username;
        }

        if ($password !== null && $password !== '') {
            $options['password'] = $password;
        }

        return new self(new SoapClient(null, $options));
    }

    public function execute(string $command): string
    {
        if (str_contains($command, "\r") || str_contains($command, "\n")) {
            throw new ToolCommandException('SOAP command failed.');
        }

        // SoapClient emits PHP warnings (not just SoapFaults) when
        // the endpoint refuses the connection; convert them so the
        // caller only ever sees the fixed ToolCommandException.
        set_error_handler(static function (int $severity, string $message): bool {
            throw new ErrorException($message, 0, $severity);
        });

        try {
            $result = $this->client->__soapCall('executeCommand', [new SoapParam($command, 'command')]);
        } catch (Throwable) {
            throw new ToolCommandException('SOAP command failed.');
        } finally {
            restore_error_handler();
        }

        if (is_string($result)) {
            return $result;
        }

        if (is_int($result) || is_float($result) || is_bool($result)) {
            return (string) $result;
        }

        return '';
    }
}
