<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Announcements\AnnouncementBodyFormatter;
use App\Announcements\AnnouncementRepositoryInterface;
use App\Announcements\AnnouncementType;
use App\Auth\AccountRepositoryInterface;
use App\Auth\AdminAccountRepositoryInterface;
use App\Session\SessionRecord;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDOException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Public announcement pages and the admin announcement editor.
 *
 * list() and detail() are public and need no session. A draft,
 * a scheduled entry and a missing slug are indistinguishable:
 * detail() answers every one of them with the same JSON 404
 * ({error: announcement_not_found}), matching the API shape
 * used by the other handlers rather than rendering a soft
 * HTML page. Bodies are plain text and templates render them
 * escaped, never as HTML.
 *
 * The admin actions need a signed-in admin session. The slug
 * is set at creation and never changes afterwards: the
 * isAdmin check reads admin_accounts alone. POSTs also need
 * the session CSRF token. The published checkbox controls
 * published_at: checked publishes a draft at the current UTC
 * time, keeps the original publish time on an already
 * published entry, and unchecked returns the entry to draft.
 * Successful admin POSTs answer 303 back to the admin list so
 * a browser form never lands on the JSON success payload.
 */
final class AnnouncementsHandler
{
    public function __construct(
        private readonly ProfileSessionResolver $resolver,
        private readonly AdminAccountRepositoryInterface $admins,
        private readonly AnnouncementRepositoryInterface $announcements,
        private readonly HttpSupport $http,
        private readonly AuthPageRenderer $pages,
        private readonly ?AccountRepositoryInterface $accounts = null,
    ) {
    }

    public function list(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $items = [];
        foreach ($this->announcements->listPublished(AnnouncementListing::LIMIT, 0) as $record) {
            $items[] = AnnouncementListing::publicItem($record);
        }

        return $this->pages->renderPublicPage($request, $response, 'announcements/list.twig', [
            'announcements' => $items,
        ]);
    }

    public function detail(
        ServerRequestInterface $request,
        ResponseInterface $response,
        string $slug,
    ): ResponseInterface {
        $record = $this->announcements->findBySlug(trim($slug));
        if ($record === null || !AnnouncementListing::isPubliclyVisible($record, self::nowUtc())) {
            return HttpSupport::jsonResponse($response, 404, ['error' => 'announcement_not_found']);
        }

        return $this->pages->renderPublicPage($request, $response, 'announcements/detail.twig', [
            'announcement' => AnnouncementListing::publicItem($record) + AnnouncementListing::renderedBody($record),
        ]);
    }

    public function changelog(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $entries = [];
        foreach ($this->announcements->listPublishedByType(AnnouncementType::Changelog, AnnouncementListing::LIMIT, 0) as $record) {
            $entries[] = AnnouncementListing::publicItem($record) + AnnouncementListing::renderedBody($record);
        }

        return $this->pages->renderPublicPage($request, $response, 'changelog.twig', [
            'entries' => $entries,
        ]);
    }

    public function adminShow(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $gate = $this->adminGate($request, $response);
        if ($gate['failure'] !== null) {
            return $gate['failure'];
        }

        $offset = AnnouncementListing::offsetFromQuery($request);
        if ($offset === null) {
            return HttpSupport::jsonResponse($response, 400, ['error' => 'invalid_offset']);
        }

        $typeFilter = trim((string) ($request->getQueryParams()['type'] ?? ''));
        $type = $typeFilter === '' ? null : AnnouncementType::tryFrom($typeFilter);
        if ($typeFilter !== '' && $type === null) {
            return HttpSupport::jsonResponse($response, 400, ['error' => 'invalid_type']);
        }

        $now = self::nowUtc();
        $records = $this->announcements->listAll(AnnouncementListing::LIMIT + 1, $offset, $type);
        $hasNext = count($records) > AnnouncementListing::LIMIT;
        $total = $this->announcements->countAll($type);
        $items = [];
        foreach (array_slice($records, 0, AnnouncementListing::LIMIT) as $record) {
            $item = AnnouncementListing::adminItem($record, $now);
            $item['author'] = $this->authorName($record->createdBy);
            $items[] = $item;
        }

        $saved = $request->getQueryParams()['saved'] ?? '';
        $flash = is_string($saved) ? self::savedMessage($saved) : '';

        return $this->pages->renderPublicPage($request, $response, 'admin/announcements.twig', array_merge([
            'announcements' => $items,
            'csrf_token' => $this->http->sessionCsrfTokenFromRequest($request),
            'offset' => $offset,
            'previous_offset' => AnnouncementListing::previousOffset($offset),
            'next_offset' => AnnouncementListing::nextOffset($offset, $hasNext),
            'type_filter' => $type === null ? '' : $type->value,
            'page_number' => intdiv($offset, AnnouncementListing::LIMIT) + 1,
            'page_count' => max(1, (int) ceil($total / AnnouncementListing::LIMIT)),
        ], $flash === '' ? [] : ['flash' => $flash]));
    }

    public function adminSave(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $gate = $this->adminGate($request, $response);
        if ($gate['failure'] !== null) {
            return $gate['failure'];
        }

        $current = $gate['session'];
        if ($current === null) {
            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        $values = $this->http->formValues($request);
        $failure = $this->http->requireCsrf($request, $response, $values);
        if ($failure !== null) {
            return $failure;
        }

        $form = AnnouncementFormValues::fromArray($values);
        if ($form === null) {
            return HttpSupport::jsonResponse($response, 400, ['error' => 'invalid_announcement']);
        }

        $now = self::nowUtc();

        if ($form->id === null) {
            if ($this->announcements->findBySlug($form->slug) !== null) {
                return HttpSupport::jsonResponse($response, 400, ['error' => 'slug_taken']);
            }

            try {
                $this->announcements->create(
                    $form->slug,
                    $form->title,
                    $form->body,
                    $form->type,
                    $form->published ? $now : null,
                    $current->accountId,
                    $now,
                    $form->footer,
                );
            } catch (PDOException $exception) {
                if (($exception->errorInfo[0] ?? null) === '23000') {
                    return HttpSupport::jsonResponse($response, 400, ['error' => 'slug_taken']);
                }

                throw $exception;
            } catch (InvalidArgumentException) {
                return HttpSupport::jsonResponse($response, 400, ['error' => 'invalid_announcement']);
            }

            return self::redirectToAdmin($response, 'created');
        }

        $existing = $this->announcements->findById($form->id);
        if ($existing === null) {
            return HttpSupport::jsonResponse($response, 404, ['error' => 'announcement_not_found']);
        }

        $publishedAt = $form->published ? ($existing->publishedAt ?? $now) : null;

        try {
            $this->announcements->update($form->id, $form->title, $form->body, $form->type, $publishedAt, $form->footer);
        } catch (InvalidArgumentException) {
            return HttpSupport::jsonResponse($response, 400, ['error' => 'invalid_announcement']);
        }

        return self::redirectToAdmin($response, 'updated');
    }

    public function adminDelete(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $gate = $this->adminGate($request, $response);
        if ($gate['failure'] !== null) {
            return $gate['failure'];
        }

        $values = $this->http->formValues($request);
        $failure = $this->http->requireCsrf($request, $response, $values);
        if ($failure !== null) {
            return $failure;
        }

        $id = AnnouncementFormValues::requestedId($values);
        if ($id === null || $id === 0) {
            return HttpSupport::jsonResponse($response, 400, ['error' => 'invalid_announcement']);
        }

        $this->announcements->delete($id);

        return self::redirectToAdmin($response, 'deleted');
    }

    /**
     * Shared admin gate: a signed-in session, then an admin
     * row. POST handlers run the CSRF gate after this one.
     *
     * @return array{session: ?SessionRecord, failure: ?ResponseInterface}
     */
    private function adminGate(ServerRequestInterface $request, ResponseInterface $response): array
    {
        $current = $this->resolver->resolve($request);
        if ($current === null) {
            return [
                'session' => null,
                'failure' => HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']),
            ];
        }

        if (!$this->admins->isAdmin($current->accountId)) {
            return [
                'session' => null,
                'failure' => HttpSupport::jsonResponse($response, 403, ['error' => 'forbidden']),
            ];
        }

        return ['session' => $current, 'failure' => null];
    }

    private static function redirectToAdmin(ResponseInterface $response, string $saved): ResponseInterface
    {
        return $response
            ->withStatus(303)
            ->withHeader('Location', '/admin/announcements?saved=' . $saved);
    }

    private static function savedMessage(string $saved): string
    {
        return match ($saved) {
            'created' => 'Entry created.',
            'updated' => 'Entry saved.',
            'deleted' => 'Entry deleted.',
            default => '',
        };
    }

    private static function nowUtc(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /**
     * Username of the account that created an entry, or a plain
     * id fallback when the account no longer exists.
     */
    private function authorName(int $accountId): string
    {
        $account = $this->accounts?->findById($accountId);

        return $account->username ?? 'account #' . $accountId;
    }
}
