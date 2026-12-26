<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\Settings\SettingsFormReader;
use App\Tests\App\Support\AdminSettingsHandlerTestCase;

final class AdminSettingsNavOrderTest extends AdminSettingsHandlerTestCase
{
    public function testAReorderedSaveIsStoredNormalised(): void
    {
        $created = $this->sessionService->create(42, 'password');
        $response = $this->post(
            '/admin/settings',
            $this->sessionCookies($created),
            $this->validBody($created->rawCsrfToken, ['nav_order' => 'map,connect,armory,boards,changelog']),
        );

        self::assertSame(303, $response->getStatusCode());
        self::assertSame(
            'map,connect,armory,boards,changelog,downloads,features,commands',
            $this->settings->getPlain('nav.order'),
        );
    }

    public function testUnknownAndDuplicateKeysNeverReachTheStoredOrder(): void
    {
        $created = $this->sessionService->create(42, 'password');
        $response = $this->post(
            '/admin/settings',
            $this->sessionCookies($created),
            $this->validBody($created->rawCsrfToken, ['nav_order' => 'boards,boards,evil,connect']),
        );

        self::assertSame(303, $response->getStatusCode());
        self::assertSame(
            'boards,connect,downloads,features,commands,armory,changelog,map',
            $this->settings->getPlain('nav.order'),
        );
    }

    public function testAnUnsetOrderReadsAsTheDefault(): void
    {
        $data = (new SettingsFormReader($this->settings))->formData('csrf-value');

        self::assertSame('connect,downloads,features,commands,armory,boards,changelog,map', $data['nav_order']);
    }

    public function testStoredOrderReadsBackAndUnknownPartsAreDropped(): void
    {
        $this->settings->setPlain('nav.order', 'changelog,boards,armory,connect,map');
        self::assertSame(
            'changelog,boards,armory,connect,map,downloads,features,commands',
            (new SettingsFormReader($this->settings))->formData('csrf')['nav_order'],
        );

        $this->settings->setPlain('nav.order', 'map,map,bogus');
        self::assertSame(
            'map,connect,downloads,features,commands,armory,boards,changelog',
            (new SettingsFormReader($this->settings))->formData('csrf')['nav_order'],
        );
    }

    public function testSettingsPageRendersTheRowsInStoredOrder(): void
    {
        $this->settings->setPlain('nav.order', 'map,connect,armory,boards,changelog');
        $created = $this->sessionService->create(42, 'password');
        $response = $this->get('/admin/settings', $this->sessionCookies($created));
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('data-nav-key="map"', $body);
        self::assertStringContainsString('value="map,connect,armory,boards,changelog,downloads,features,commands"', $body);
        self::assertLessThan(
            strpos($body, 'data-nav-key="connect"'),
            strpos($body, 'data-nav-key="map"'),
        );
    }
}
