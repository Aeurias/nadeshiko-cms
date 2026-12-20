<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Modules;

use Closure;
use Throwable;

/**
 * The hook table modules attach to.
 *
 * Two kinds of event, the familiar pair from most extension systems:
 * - filters transform a value: each listener receives the current
 *   value plus the payload and returns the new value.
 * - actions observe an event: listeners receive the payload and
 *   their return value is ignored.
 *
 * A failing listener is isolated: the exception is swallowed, the
 * previous value is kept and the rest of the listeners still run, so
 * a broken module can never take down a page.
 */
final class ModuleRegistry
{
    /**
     * @var array<string, list<Closure>>
     */
    private array $filters = [];

    /**
     * @var array<string, list<Closure>>
     */
    private array $actions = [];

    /**
     * @param Closure(mixed, array<string, mixed>): mixed $listener
     */
    public function on(string $event, Closure $listener): void
    {
        $this->filters[$event][] = $listener;
    }

    /**
     * @param Closure(array<string, mixed>): void $listener
     */
    public function action(string $event, Closure $listener): void
    {
        $this->actions[$event][] = $listener;
    }

    /**
     * Capture the current hook table so a failed registration can
     * be rolled back without losing hooks attached earlier.
     */
    public function snapshot(): self
    {
        return clone $this;
    }

    /**
     * Restore a snapshot taken by snapshot(), discarding every hook
     * added since.
     */
    public function restore(self $snapshot): void
    {
        $this->filters = $snapshot->filters;
        $this->actions = $snapshot->actions;
    }

    /**
     * Run a value through every listener registered for the event.
     *
     * @param array<string, mixed> $payload
     */
    public function filter(string $event, mixed $value, array $payload = []): mixed
    {
        foreach ($this->filters[$event] ?? [] as $listener) {
            try {
                $value = $listener($value, $payload);
            } catch (Throwable) {
            }
        }

        return $value;
    }

    /**
     * Notify every listener registered for the event.
     *
     * @param array<string, mixed> $payload
     */
    public function dispatch(string $event, array $payload = []): void
    {
        foreach ($this->actions[$event] ?? [] as $listener) {
            try {
                $listener($payload);
            } catch (Throwable) {
            }
        }
    }
}
