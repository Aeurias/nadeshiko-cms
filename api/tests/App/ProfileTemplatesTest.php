<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use Slim\Views\Twig;

final class ProfileTemplatesTest extends ProfilePagesTestCase
{
    public function testCharactersTemplateEscapesHostileValues(): void
    {
        $view = Twig::create($this->templatesPath(), [
            'cache' => false,
            'autoescape' => 'html',
        ]);
        $response = $view->render($this->response(), 'profile/characters.twig', [
            'characters' => [
                [
                    'name' => '<script>alert("xss")</script>',
                    'level' => 80,
                    'class_name' => '"><img src=x onerror=alert(1)>',
                    'race_name' => 'Human',
                    'online' => true,
                ],
            ],
        ]);

        $body = (string) $response->getBody();
        self::assertStringContainsString('Your characters', $body);
        self::assertStringContainsString('&lt;script&gt;', $body);
        self::assertStringNotContainsString('<script>alert', $body);
        self::assertStringNotContainsString('<img src=x', $body);
        self::assertStringContainsString('Online', $body);
    }

    public function testSecurityActivityTemplateEscapesHostileValues(): void
    {
        $view = Twig::create($this->templatesPath(), [
            'cache' => false,
            'autoescape' => 'html',
        ]);
        $response = $view->render($this->response(), 'profile/security-activity.twig', [
            'events' => [
                [
                    'event_label' => '<b>Bad</b>',
                    'created_at' => '2026-12-16 12:00:00 UTC',
                    'ip_address' => '1.2.3.4"><svg onload=alert(3)>',
                    'user_agent' => '<script>alert(2)</script>',
                    'auth_method' => 'passkey',
                ],
            ],
        ]);

        $body = (string) $response->getBody();
        self::assertStringContainsString('Security activity', $body);
        self::assertStringContainsString('&lt;script&gt;', $body);
        self::assertStringNotContainsString('<script>alert', $body);
        self::assertStringNotContainsString('<svg onload', $body);
        self::assertStringNotContainsString('<b>Bad</b>', $body);
    }

    public function testCharactersAndSecurityTemplatesRenderEmptyStates(): void
    {
        $view = Twig::create($this->templatesPath(), [
            'cache' => false,
            'autoescape' => 'html',
        ]);

        $characters = $view->render($this->response(), 'profile/characters.twig', ['characters' => []]);
        self::assertStringContainsString('You have no characters to show right now.', (string) $characters->getBody());

        $security = $view->render($this->response(), 'profile/security-activity.twig', ['events' => []]);
        self::assertStringContainsString('No security activity to show right now.', (string) $security->getBody());
    }
}
