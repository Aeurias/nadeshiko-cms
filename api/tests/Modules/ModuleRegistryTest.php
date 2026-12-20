<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Modules;

use App\Modules\ModuleRegistry;
use PHPUnit\Framework\TestCase;

final class ModuleRegistryTest extends TestCase
{
    public function testFiltersRunInRegistrationOrderAndReceiveThePayload(): void
    {
        $registry = new ModuleRegistry();
        $seen = [];
        $registry->on('greeting', static function (mixed $value, array $payload) use (&$seen): mixed {
            $seen[] = $payload['id'];

            return $value . '-one';
        });
        $registry->on('greeting', static fn (mixed $value): mixed => $value . '-two');

        self::assertSame('hello-one-two', $registry->filter('greeting', 'hello', ['id' => 7]));
        self::assertSame([7], $seen);
    }

    public function testAFailingFilterKeepsTheValueAndTheRestRun(): void
    {
        $registry = new ModuleRegistry();
        $registry->on('value', static fn (mixed $value): mixed => $value . '-before');
        $registry->on('value', static function (mixed $value): mixed {
            throw new \RuntimeException('broken module');
        });
        $registry->on('value', static fn (mixed $value): mixed => $value . '-after');

        self::assertSame('x-before-after', $registry->filter('value', 'x'));
    }

    public function testActionsObserveAndAreIsolated(): void
    {
        $calls = [];
        $registry = new ModuleRegistry();
        $registry->action('login', static function (array $payload) use (&$calls): void {
            $calls[] = 'first:' . $payload['account'];
        });
        $registry->action('login', static function (array $payload): void {
            throw new \RuntimeException('broken module');
        });
        $registry->action('login', static function (array $payload) use (&$calls): void {
            $calls[] = 'last:' . $payload['account'];
        });

        $registry->dispatch('login', ['account' => 42]);

        self::assertSame(['first:42', 'last:42'], $calls);
    }

    public function testRestoringASnapshotDiscardsHooksAddedAfterIt(): void
    {
        $calls = [];
        $registry = new ModuleRegistry();
        $registry->on('value', static fn (mixed $value): mixed => $value . '-kept');
        $registry->action('event', static function (array $payload) use (&$calls): void {
            $calls[] = 'kept';
        });
        $snapshot = $registry->snapshot();

        $registry->on('value', static fn (mixed $value): mixed => $value . '-dropped');
        $registry->action('event', static function (array $payload) use (&$calls): void {
            $calls[] = 'dropped';
        });

        $registry->restore($snapshot);

        self::assertSame('x-kept', $registry->filter('value', 'x'));
        $registry->dispatch('event');
        self::assertSame(['kept'], $calls);
    }

    public function testUnknownEventsPassThrough(): void
    {
        $registry = new ModuleRegistry();
        $received = [];
        $registry->action('known-event', static function (array $payload) use (&$received): void {
            $received[] = $payload;
        });

        self::assertSame('unchanged', $registry->filter('nobody-listens', 'unchanged'));
        $registry->dispatch('nobody-listens');
        self::assertSame([], $received);
    }
}
