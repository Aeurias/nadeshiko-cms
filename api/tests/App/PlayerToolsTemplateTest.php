<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\Tool\ToolCommandException;
use Slim\Views\Twig;

final class PlayerToolsTemplateTest extends PlayerToolsTestCase
{
    public function testPlayerToolsTemplateRendersEightFormsForOwnCharacters(): void
    {
        $view = Twig::create($this->templatesPath(), [
            'cache' => false,
            'autoescape' => 'html',
        ]);
        $response = $view->render($this->response(), 'tools/player-tools.twig', [
            'csrf_token' => 'csrf-value',
            'characters' => [
                ['name' => 'Testname', 'level' => 80],
            ],
        ]);

        $body = (string) $response->getBody();
        self::assertStringContainsString('Player tools', $body);
        self::assertStringContainsString('action="/tools/unstuck"', $body);
        self::assertStringContainsString('action="/tools/dump"', $body);
        self::assertStringContainsString('action="/tools/rename"', $body);
        self::assertStringContainsString('action="/tools/customise"', $body);
        self::assertStringContainsString('action="/tools/race-change"', $body);
        self::assertStringContainsString('action="/tools/deleted-restore"', $body);
        self::assertStringContainsString('Mail and recovered items', $body);
        self::assertSame(6, substr_count($body, 'name="_csrf" value="csrf-value"'));
        self::assertSame(7, substr_count($body, 'name="character"'));
        self::assertStringContainsString('Rename my character', $body);
        self::assertStringContainsString('Customise my character', $body);
        self::assertStringContainsString('Restore this character', $body);
        self::assertStringContainsString('<option value="Testname">Testname (level 80)</option>', $body);
        self::assertStringNotContainsString('No characters on this account.', $body);
        self::assertStringNotContainsString('Tool history', $body);
    }

    public function testPlayerToolsTemplateRendersHistoryEntriesWhenSupplied(): void
    {
        $view = Twig::create($this->templatesPath(), [
            'cache' => false,
            'autoescape' => 'html',
        ]);
        $response = $view->render($this->response(), 'tools/player-tools.twig', [
            'csrf_token' => 'csrf-value',
            'characters' => [
                ['name' => 'Testname', 'level' => 80],
            ],
            'history' => [
                [
                    'tool' => 'character.rename',
                    'character_name' => 'Testname',
                    'item_id' => null,
                    'success' => true,
                    'error_class' => null,
                    'created_at' => '2026-12-16 12:00:00',
                ],
                [
                    'tool' => 'character.customise',
                    'character_name' => null,
                    'item_id' => null,
                    'success' => false,
                    'error_class' => 'ToolCommandException',
                    'created_at' => '2026-12-15 12:00:00',
                ],
            ],
        ]);

        $body = (string) $response->getBody();
        self::assertStringContainsString('Tool history', $body);
        self::assertStringContainsString('character.rename — Testname — succeeded — 2026-12-16 12:00:00', $body);
        self::assertStringContainsString('character.customise —  — failed — 2026-12-15 12:00:00', $body);
    }

    public function testPlayerToolsTemplateRendersEmptyStateWithFormsStillPresent(): void
    {
        $view = Twig::create($this->templatesPath(), [
            'cache' => false,
            'autoescape' => 'html',
        ]);
        $response = $view->render($this->response(), 'tools/player-tools.twig', [
            'csrf_token' => 'csrf-value',
            'characters' => [],
        ]);

        $body = (string) $response->getBody();
        self::assertStringContainsString('No characters on this account.', $body);
        self::assertStringContainsString('action="/tools/unstuck"', $body);
        self::assertStringContainsString('action="/tools/dump"', $body);
        self::assertStringContainsString('action="/tools/rename"', $body);
        self::assertStringContainsString('action="/tools/customise"', $body);
        self::assertStringContainsString('action="/tools/race-change"', $body);
        self::assertStringContainsString('action="/tools/deleted-restore"', $body);
        self::assertSame(0, substr_count($body, '<option'));
        self::assertStringContainsString('disabled', $body);
    }

    public function testMailAndRecoveryRowsRenderTheirActions(): void
    {
        $view = Twig::create($this->templatesPath(), [
            'cache' => false,
            'autoescape' => 'html',
        ]);
        $response = $view->render($this->response(), 'tools/player-tools.twig', [
            'csrf_token' => 'csrf-value',
            'characters' => [
                ['name' => 'Testname', 'level' => 80],
            ],
            'selected_character' => 'Testname',
            'mail' => [
                [
                    'id' => 42,
                    'subject' => 'Auction won',
                    'sender_name' => 'Seller',
                    'money' => 150,
                    'attachment_count' => 2,
                    'delivered_at' => '2026-12-16 12:00:00 UTC',
                ],
            ],
            'recovery_items' => [
                [
                    'id' => 7,
                    'label' => 'Thunderfury, Blessed Blade of the Windseeker',
                    'count' => 1,
                    'deleted_at' => '2026-12-15 09:30:00 UTC',
                ],
            ],
        ]);

        $body = (string) $response->getBody();
        self::assertStringContainsString('Auction won', $body);
        self::assertStringContainsString('From Seller', $body);
        self::assertStringContainsString('2 attachments', $body);
        self::assertStringContainsString('150 copper', $body);
        self::assertStringContainsString('name="mail_id" value="42"', $body);
        self::assertStringContainsString('Thunderfury, Blessed Blade of the Windseeker', $body);
        self::assertStringContainsString('Deleted 2026-12-15 09:30:00 UTC', $body);
        self::assertStringContainsString('name="restore_id" value="7"', $body);
        self::assertStringContainsString('action="/tools/mail-return"', $body);
        self::assertStringContainsString('action="/tools/item-restore"', $body);
        self::assertSame(2, substr_count($body, 'name="character" value="Testname"'));
    }

    public function testMailAndRecoveryEmptyStatesRenderForASelectedCharacter(): void
    {
        $view = Twig::create($this->templatesPath(), [
            'cache' => false,
            'autoescape' => 'html',
        ]);
        $response = $view->render($this->response(), 'tools/player-tools.twig', [
            'csrf_token' => 'csrf-value',
            'characters' => [
                ['name' => 'Testname', 'level' => 80],
            ],
            'selected_character' => 'Testname',
        ]);

        $body = (string) $response->getBody();
        self::assertStringContainsString('No mail to return right now.', $body);
        self::assertStringContainsString('No recoverable items right now.', $body);
    }

    public function testPendingChangesRenderAsABanner(): void
    {
        $view = Twig::create($this->templatesPath(), [
            'cache' => false,
            'autoescape' => 'html',
        ]);
        $response = $view->render($this->response(), 'tools/player-tools.twig', [
            'csrf_token' => 'csrf-value',
            'characters' => [
                ['name' => 'Testname', 'level' => 80, 'pending' => ['Rename', 'Faction change']],
                ['name' => 'Otherone', 'level' => 12, 'pending' => []],
            ],
        ]);

        $body = (string) $response->getBody();
        self::assertStringContainsString('Waiting for your next login', $body);
        self::assertStringContainsString('<b>Testname</b>: Rename, Faction change', $body);
        self::assertStringNotContainsString('<b>Otherone</b>', $body);
    }

    public function testNoticeAndErrorRenderAboveTheTools(): void
    {
        $view = Twig::create($this->templatesPath(), [
            'cache' => false,
            'autoescape' => 'html',
        ]);
        $response = $view->render($this->response(), 'tools/player-tools.twig', [
            'csrf_token' => 'csrf-value',
            'characters' => [],
            'notice' => 'Rename queued. Choose the new name in the game client at your next login.',
            'error' => 'That tool is turned off on this site.',
        ]);

        $body = (string) $response->getBody();
        self::assertStringContainsString('class="cms-tool-notice" role="status"', $body);
        self::assertStringContainsString('Rename queued.', $body);
        self::assertStringContainsString('class="cms-auth-error" role="alert"', $body);
        self::assertStringContainsString('That tool is turned off on this site.', $body);
    }

    public function testPlayerToolsTemplateEscapesHostileCharacterNames(): void
    {
        $view = Twig::create($this->templatesPath(), [
            'cache' => false,
            'autoescape' => 'html',
        ]);
        $response = $view->render($this->response(), 'tools/player-tools.twig', [
            'csrf_token' => 'csrf-value',
            'characters' => [
                ['name' => '<script>alert("xss")</script>', 'level' => 80],
            ],
        ]);

        $body = (string) $response->getBody();
        self::assertStringContainsString('&lt;script&gt;', $body);
        self::assertStringNotContainsString('<script>alert', $body);
    }
}
