<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App;

use App\App\Http\ArmorySearchHandler;
use App\App\Http\AuthPageRenderer;
use App\App\Http\CharacterDetailHandler;
use App\App\Http\GuildViewerHandler;
use App\App\Http\HttpSupport;
use App\App\Http\ProfileSessionResolver;
use App\Auth\TokenService;
use App\Auth\TurnstileVerificationResult;
use App\Auth\TurnstileVerifierInterface;
use App\Characters\BotExclusionRepositoryInterface;
use App\Characters\BotExclusionService;
use App\Characters\CharacterRecord;
use App\Characters\CharacterRepositoryInterface;
use App\RateLimit\InMemoryRateLimiter;
use App\RateLimit\ProgressiveDelayPolicy;
use App\RateLimit\RateLimitScope;
use App\Session\CreatedSession;
use App\Settings\SettingsEncryption;
use App\Settings\SiteSettingRecord;
use App\Settings\SiteSettingsRepositoryInterface;
use App\Settings\SiteSettingsService;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Tests\Auth\InMemorySessionRepository;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use App\Tests\App\Support\ArmoryHandlersTestCase;
use App\Tests\App\Support\ArmoryFakeBotExclusionRepository;
use App\Tests\App\Support\ArmoryFakeCharacterRepository;
use App\Tests\App\Support\ArmoryFakeSiteSettingsRepository;
use App\Tests\App\Support\ArmoryFakeTurnstile;

final class ArmorySearchHandlerTest extends ArmoryHandlersTestCase
{
    public function testSearchShowRendersBareForm(): void
    {
        $current = $this->sessionService->create(42, 'password');

        $response = $this->searchHandler->show(
            $this->getRequest('/armory/search', $this->sessionCookies($current)),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('armory/search.twig', $this->lastTemplate);
        self::assertSame('', $this->lastPageData['query'] ?? null);
        self::assertArrayHasKey('error', $this->lastPageData);
        self::assertNull($this->lastPageData['error']);
        self::assertArrayHasKey('result_character', $this->lastPageData);
        self::assertNull($this->lastPageData['result_character']);

        $body = (string) $response->getBody();
        self::assertStringContainsString('Armory search', $body);
        self::assertStringContainsString('action="/armory/search"', $body);
        self::assertStringContainsString('name="q"', $body);
    }

    public function testSearchShortQueryReturnsErrorPageWithoutLookup(): void
    {
        $current = $this->sessionService->create(42, 'password');

        $response = $this->searchHandler->search(
            $this->getRequest('/armory/search', $this->sessionCookies($current), ['q' => ' ab ']),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('armory/search.twig', $this->lastTemplate);
        self::assertNull($this->characterRepository->lastFindByName);
        self::assertSame('ab', $this->lastPageData['query'] ?? null);
        self::assertSame('Enter at least 3 characters.', $this->lastPageData['error'] ?? null);
        self::assertNull($this->lastPageData['result_character'] ?? null);
        self::assertStringContainsString('Enter at least 3 characters.', (string) $response->getBody());
    }

    public function testSearchFoundShowsResultCardAndCharacterLink(): void
    {
        $current = $this->sessionService->create(42, 'password');

        $response = $this->searchHandler->search(
            $this->getRequest('/armory/search', $this->sessionCookies($current), ['q' => '  Jaina  ']),
            $this->response(),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('armory/search.twig', $this->lastTemplate);
        self::assertSame('Jaina', $this->characterRepository->lastFindByName);
        self::assertSame('Jaina', $this->lastPageData['query'] ?? null);
        self::assertNull($this->lastPageData['error'] ?? null);

        $result = $this->lastPageData['result_character'] ?? null;
        self::assertIsArray($result);
        self::assertSame(502, $result['guid'] ?? null);
        self::assertSame('Jaina', $result['name'] ?? null);
        self::assertSame(79, $result['level'] ?? null);
        self::assertSame('Mage', $result['class_name'] ?? null);
        self::assertSame('Blood Elf', $result['race_name'] ?? null);
        self::assertFalse($result['online'] ?? null);

        $body = (string) $response->getBody();
        self::assertStringContainsString('/armory/character/502', $body);
        self::assertStringContainsString('Jaina', $body);
        self::assertStringContainsString('Mage', $body);
        self::assertStringContainsString('Blood Elf', $body);
    }

    public function testSearchNotFoundAndBotExcludedReadTheSame(): void
    {
        $current = $this->sessionService->create(42, 'password');
        $cookies = $this->sessionCookies($current);

        $missing = $this->searchHandler->search(
            $this->getRequest('/armory/search', $cookies, ['q' => 'Nobody']),
            $this->response(),
        );
        self::assertSame(200, $missing->getStatusCode());
        self::assertSame('No character found.', $this->lastPageData['error'] ?? null);
        self::assertNull($this->lastPageData['result_character'] ?? null);
        self::assertStringContainsString('No character found.', (string) $missing->getBody());

        $botByGuid = $this->searchHandler->search(
            $this->getRequest('/armory/search', $cookies, ['q' => 'Botty']),
            $this->response(),
        );
        self::assertSame(200, $botByGuid->getStatusCode());
        self::assertStringContainsString('No character found.', (string) $botByGuid->getBody());
        self::assertNull($this->lastPageData['result_character'] ?? null);

        $botByAccount = $this->searchHandler->search(
            $this->getRequest('/armory/search', $cookies, ['q' => 'Accountbot']),
            $this->response(),
        );
        self::assertSame(200, $botByAccount->getStatusCode());
        self::assertStringContainsString('No character found.', (string) $botByAccount->getBody());
        self::assertNull($this->lastPageData['result_character'] ?? null);
    }

    public function testSearchWithoutRemoteAddrSharesTheUnknownRateLimitBucket(): void
    {
        $limiter = new InMemoryRateLimiter(new ProgressiveDelayPolicy(fn (): DateTimeImmutable => $this->now));
        $http = new HttpSupport($this->csrfService, $this->sessionService, new ArmoryFakeTurnstile(), $limiter);

        $renderer = function (string $template, array $data): string {
            $this->lastTemplate = $template;
            $this->lastPageData = $data;

            return 'PAGE:' . $template;
        };
        $handler = new ArmorySearchHandler(
            $this->resolver,
            $this->characterRepository,
            null,
            new AuthPageRenderer($this->csrfService, $renderer),
            null,
            $http,
        );

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $limiter->recordFailure(RateLimitScope::ArmorySearch->value, 'unknown');
        }

        $current = $this->sessionService->create(42, 'password');
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/armory/search')
            ->withCookieParams($this->sessionCookies($current))
            ->withQueryParams(['q' => 'Jaina']);

        $response = $handler->search($request, $this->response());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Too many searches. Try again soon.', $this->lastPageData['error'] ?? null);
        self::assertNull($this->lastPageData['result_character'] ?? null);
        self::assertNull($this->characterRepository->lastFindByName);
    }
}
