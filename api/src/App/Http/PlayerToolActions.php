<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Tool\CustomiseTool;
use App\Tool\DeletedRestoreTool;
use App\Tool\ItemRestoreTool;
use App\Tool\MailReturnTool;
use App\Tool\RaceChangeTool;
use App\Tool\RenameTool;
use App\Tool\UnstuckTool;
use App\Tool\CharacterDumpTool;
use App\Characters\CharacterRepositoryInterface;
use App\RateLimit\RateLimitScope;
use App\Session\SessionRecord;
use App\Settings\SiteSettingsService;
use App\Tool\ToolAccessException;
use App\Tool\ToolCommandException;
use Closure;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The player tool actions behind the tools page.
 *
 * One pipeline for every tool: session, CSRF, optional enable toggle,
 * rate limit, optional 503 for an unwired tool, character and id
 * validation, then the audited call. Completed attempts are recorded in
 * the rate limiter; validation failures are not.
 *
 * Browser form posts are redirected back to the tools page with a
 * notice or error code the page turns into a message, because a form
 * post cannot read a JSON answer. API clients keep the JSON answer.
 */
final class PlayerToolActions
{
    private const string CHARACTER_NAME_PATTERN = '/^[A-Za-z]{2,12}$/';

    public function __construct(
        private readonly ProfileSessionResolver $resolver,
        private readonly HttpSupport $http,
        private readonly UnstuckTool $unstuck,
        private readonly MailReturnTool $mailReturn,
        private readonly ItemRestoreTool $itemRestore,
        private readonly CharacterDumpTool $dump,
        private readonly ?SiteSettingsService $settings = null,
        private readonly ?RenameTool $rename = null,
        private readonly ?CustomiseTool $customise = null,
        private readonly ?RaceChangeTool $raceChange = null,
        private readonly ?DeletedRestoreTool $deletedRestore = null,
    ) {
    }

    public function unstuck(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->handleAction(
            $request,
            $response,
            RateLimitScope::ToolUnstuck,
            fn (SessionRecord $current, string $name): string => $this->unstuck->unstuck($current->accountId, $name),
            successCode: 'unstuck',
        );
    }

    public function mailReturn(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->handleAction(
            $request,
            $response,
            RateLimitScope::ToolMailReturn,
            fn (SessionRecord $current, string $name, ?int $mailId): string => $this->mailReturn->returnMail($current->accountId, $name, (int) $mailId),
            idKey: 'mail_id',
            idError: 'invalid_mail',
            successCode: 'mail_returned',
        );
    }

    public function itemRestore(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->handleAction(
            $request,
            $response,
            RateLimitScope::ToolItemRestore,
            fn (SessionRecord $current, string $name, ?int $restoreId): string => $this->itemRestore->restore($current->accountId, $name, (int) $restoreId),
            idKey: 'restore_id',
            idError: 'invalid_restore',
            successCode: 'item_restored',
        );
    }

    public function dump(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->handleAction(
            $request,
            $response,
            RateLimitScope::ToolDump,
            fn (SessionRecord $current, string $name): string => $this->dump->dump($current->accountId, $name),
            successCode: 'dump_written',
        );
    }

    public function rename(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $rename = $this->rename;

        return $this->handleAction(
            $request,
            $response,
            RateLimitScope::ToolRename,
            $rename === null ? null : fn (SessionRecord $current, string $name): string => $rename->rename($current->accountId, $name),
            settingKey: 'tool.rename.enabled',
            successCode: 'rename_queued',
        );
    }

    public function customise(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $customise = $this->customise;

        return $this->handleAction(
            $request,
            $response,
            RateLimitScope::ToolCustomise,
            $customise === null ? null : fn (SessionRecord $current, string $name): string => $customise->customise($current->accountId, $name),
            settingKey: 'tool.customise.enabled',
            settingDefault: true,
            successCode: 'customise_queued',
        );
    }

    public function raceChange(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $raceChange = $this->raceChange;

        return $this->handleAction(
            $request,
            $response,
            RateLimitScope::ToolRaceChange,
            $raceChange === null ? null : fn (SessionRecord $current, string $name): string => $raceChange->changeRace($current->accountId, $name),
            settingKey: 'tool.racechange.enabled',
            successCode: 'race_change_queued',
        );
    }

    public function deletedRestore(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $deletedRestore = $this->deletedRestore;

        return $this->handleAction(
            $request,
            $response,
            RateLimitScope::ToolDeletedRestore,
            $deletedRestore === null ? null : fn (SessionRecord $current, string $name): string => $deletedRestore->restore($current->accountId, $name),
            settingKey: 'tool.deletedrestore.enabled',
            successCode: 'deleted_restored',
        );
    }

    /**
     * @param (Closure(SessionRecord, string, ?int): string)|null $run Null means the tool is not wired: 503.
     */
    private function handleAction(
        ServerRequestInterface $request,
        ResponseInterface $response,
        RateLimitScope $scope,
        ?Closure $run,
        ?string $settingKey = null,
        bool $settingDefault = false,
        ?string $idKey = null,
        ?string $idError = null,
        string $successCode = 'done',
    ): ResponseInterface {
        $current = $this->resolver->resolve($request);
        if ($current === null) {
            return $this->answer($request, $response, 401, 'authentication_required');
        }

        $values = $this->http->formValues($request);
        $failure = $this->http->requireCsrf($request, $response, $values);
        if ($failure !== null) {
            return $this->answer($request, $response, 400, 'csrf_failed', $failure);
        }

        if ($settingKey !== null && !($this->settings?->getBool($settingKey, $settingDefault) ?? $settingDefault)) {
            return $this->answer($request, $response, 403, 'tool_disabled');
        }

        $decision = $this->http->checkRateLimit($scope->value, (string) $current->accountId);
        if (!$decision->allowed) {
            return $this->answer($request, $response, 429, 'rate_limited', retryAfter: $decision->retryAfterSeconds);
        }

        if ($run === null) {
            return $this->answer($request, $response, 503, 'tool_unavailable');
        }

        $characterName = $this->characterName($values);
        if ($characterName === null) {
            return $this->answer($request, $response, 400, 'invalid_character');
        }

        $id = null;
        if ($idKey !== null) {
            $id = $this->positiveId($values, $idKey);
            if ($id === null) {
                return $this->answer($request, $response, 400, (string) $idError);
            }
        }

        return $this->runToolAction($request, $response, $scope, (string) $current->accountId, fn (): string => $run($current, $characterName, $id), $successCode);
    }

    /**
     * @param Closure(): string $run Counts every completed attempt except InvalidArgumentException.
     */
    private function runToolAction(
        ServerRequestInterface $request,
        ResponseInterface $response,
        RateLimitScope $scope,
        string $identifier,
        Closure $run,
        string $successCode,
    ): ResponseInterface {
        try {
            $run();
        } catch (ToolAccessException) {
            $this->recordToolAttempt($scope, $identifier);

            return $this->answer($request, $response, 404, 'character_not_found');
        } catch (ToolCommandException) {
            $this->recordToolAttempt($scope, $identifier);

            return $this->answer($request, $response, 502, 'tool_failed');
        } catch (InvalidArgumentException) {
            return $this->answer($request, $response, 400, 'invalid_character');
        }

        $this->recordToolAttempt($scope, $identifier);

        return $this->answer($request, $response, 200, null, null, $successCode);
    }

    /**
     * HTML form posts go back to the page with a code the page maps to a
     * message; API clients get the JSON answer with the real status.
     */
    private function answer(
        ServerRequestInterface $request,
        ResponseInterface $response,
        int $status,
        ?string $errorCode,
        ?ResponseInterface $failure = null,
        ?string $successCode = null,
        ?int $retryAfter = null,
    ): ResponseInterface {
        return PlayerToolAnswer::answer($request, $response, $status, $errorCode, $failure, $successCode, $retryAfter);
    }

    private function recordToolAttempt(RateLimitScope $scope, string $identifier): void
    {
        // A completed use counts like a registration: success would erase the counter.
        $this->http->recordRateLimitFailure($scope->value, $identifier);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function characterName(array $values): ?string
    {
        $name = trim(HttpSupport::stringValue($values, 'character'));

        return preg_match(self::CHARACTER_NAME_PATTERN, $name) === 1 ? $name : null;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function positiveId(array $values, string $key): ?int
    {
        $value = $values[$key] ?? null;
        if (is_string($value)) {
            $value = ctype_digit(trim($value)) ? (int) trim($value) : 0;
        }

        return is_int($value) && $value > 0 ? $value : null;
    }
}
