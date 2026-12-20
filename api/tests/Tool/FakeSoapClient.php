<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Tool;

use SoapClient;
use SoapFault;
use SoapParam;

/**
 * SoapClient double with no WSDL and no network: the parent
 * constructor runs in non-WSDL mode against a dead loopback
 * location, and __soapCall records the call, then either
 * throws $fault or returns $result without any transport.
 */
final class FakeSoapClient extends SoapClient
{
    /** @var list<array{name: string, command: string}> */
    public array $calls = [];

    public mixed $result = 'stub reply';

    public ?SoapFault $fault = null;

    public function __construct()
    {
        parent::__construct(null, [
            'location' => 'http://127.0.0.1:1/',
            'uri' => 'urn:AC',
            'soap_version' => SOAP_1_1,
        ]);
    }

    /**
     * @param array<mixed, mixed> $args
     * @param array<mixed, mixed>|null $options
     * @param mixed $outputHeaders
     */
    public function __soapCall(string $name, array $args, ?array $options = null, $inputHeaders = null, &$outputHeaders = null): mixed
    {
        $command = '';
        $first = $args[0] ?? null;
        if ($first instanceof SoapParam) {
            $properties = get_object_vars($first);
            $value = $properties['param_data'] ?? null;
            $command = is_string($value) ? $value : '';
        }

        $this->calls[] = ['name' => $name, 'command' => $command];

        if ($this->fault !== null) {
            throw $this->fault;
        }

        return $this->result;
    }
}
