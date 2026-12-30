<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Auth\AccountRepositoryInterface;
use App\Auth\AdminAccountRepositoryInterface;
use App\Mail\MailerInterface;
use App\Session\CsrfService;
use App\Session\SessionRecord;
use App\App\Http\Support\AdminClientDataStatus;
use App\Settings\BrandingAssets;
use App\Settings\BrandingFileInspector;
use App\Settings\SettingsFormReader;
use App\Settings\SettingsFormValidator;
use App\Settings\SettingsFormValues;
use App\Settings\SettingsFormWriter;
use App\Settings\SiteSettingsService;
use Closure;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Admin site settings page and its actions.
 *
 * This is the HTTP facade: it owns the gate order and delegates the
 * form work. Gate order for every method: resolve the signed-in
 * session (401 authentication_required when there is none), then
 * check it belongs to an administrator (403 admin_required). These
 * are read-only lookups. save() and sendTestMail() then run the
 * CSRF gate before any validation, file or repository call.
 *
 * SettingsFormReader assembles the page data, SettingsFormValidator
 * checks the whole form, SettingsFormWriter collects the write map
 * and stores it in one batch, BrandingAssets validates and stores the
 * branding uploads from the same form, and TestMailSender sends the
 * test email to the administrator's stored address.
 */
final class AdminSettingsHandler
{
    public function __construct(
        private readonly ProfileSessionResolver $resolver,
        private readonly AdminAccountRepositoryInterface $admins,
        private readonly SiteSettingsService $settings,
        private readonly HttpSupport $http,
        private readonly AuthPageRenderer $pages,
        private readonly ?MailerInterface $mailer = null,
        private readonly ?AccountRepositoryInterface $accounts = null,
        /** @var null|Closure(string): ?string */
        private readonly ?Closure $storedEmailLookup = null,
        private readonly ?BrandingAssets $branding = null,
    ) {
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $gate = $this->requireAdmin($request, $response);
        if ($gate instanceof ResponseInterface) {
            return $gate;
        }

        return $this->renderSettings($request, $response);
    }

    public function save(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $gate = $this->requireAdmin($request, $response);
        if ($gate instanceof ResponseInterface) {
            return $gate;
        }

        $values = $this->http->formValues($request);
        $failure = $this->http->requireCsrf($request, $response, $values);
        if ($failure !== null) {
            return $failure;
        }

        $validated = SettingsFormValidator::validate($values);
        if ($validated === null) {
            return HttpSupport::jsonResponse($response, 400, ['error' => 'invalid_settings']);
        }

        (new SettingsFormWriter($this->settings))->write($values, $validated);

        $branding = $this->saveBrandingFields($request, $values);
        if ($branding['errors'] !== []) {
            return $this->renderSettings($request, $response, [
                'flash' => implode(' ', array_merge(['Settings saved.'], $branding['messages'])),
                'errors' => $branding['errors'],
            ]);
        }

        // Post/Redirect/Get: a browser form always lands back on the
        // settings page, which shows the saved notice. A JSON client
        // gets the same 303, which it can follow.
        return $response
            ->withStatus(303)
            ->withHeader('Location', '/admin/settings?saved=settings');
    }

    /**
     * Store the branding fields submitted with the main settings form.
     *
     * A rejected upload or wordmark value is reported while the other
     * branding changes and the main settings still apply. CSRF has
     * already passed before this method runs.
     *
     * @param array<string, mixed> $values
     * @return array{messages: list<string>, errors: list<string>}
     */
    private function saveBrandingFields(ServerRequestInterface $request, array $values): array
    {
        $assets = $this->brandingAssets();
        // getUploadedFiles() is the PSR-7 view of $_FILES, filled by the
        // server request factory for a multipart post.
        $uploaded = $request->getUploadedFiles();
        $messages = [];
        $errors = [];

        foreach (BrandingAssets::kinds() as $kind) {
            $label = BrandingAssets::label($kind);
            $file = $uploaded[$kind] ?? null;

            if ($file instanceof UploadedFileInterface && $file->getError() !== UPLOAD_ERR_NO_FILE) {
                try {
                    $stored = $assets->store($kind, $file);
                    $this->settings->setPlain(BrandingAssets::settingKey($kind), $stored);
                    $messages[] = $label . ' updated.';
                } catch (InvalidArgumentException $exception) {
                    $errors[] = $exception->getMessage();
                }

                continue;
            }

            if (SettingsFormValues::checkbox($values, 'reset_' . $kind)) {
                $assets->reset($kind);
                $this->settings->delete(BrandingAssets::settingKey($kind));
                $messages[] = $label . ' reset.';
            }
        }

        if (array_key_exists('wordmark_text', $values)) {
            $wordmarkText = trim(SettingsFormValues::rawString($values, 'wordmark_text'));
            if (mb_strlen($wordmarkText) > 64) {
                $errors[] = 'The wordmark text must be 64 characters or fewer.';
            } else {
                $wordmarkText === ''
                    ? $this->settings->delete('branding.wordmark_text')
                    : $this->settings->setPlain('branding.wordmark_text', $wordmarkText);
            }
        }

        if (array_key_exists('wordmark_align', $values)) {
            $align = strtolower(trim(SettingsFormValues::rawString($values, 'wordmark_align')));
            if ($align === '') {
                $this->settings->delete('branding.wordmark_align');
            } elseif (in_array($align, ['left', 'center', 'right'], true)) {
                $this->settings->setPlain('branding.wordmark_align', $align);
            } else {
                $errors[] = 'The wordmark alignment must be left, centre or right.';
            }
        }

        return ['messages' => $messages, 'errors' => $errors];
    }

    /**
     * Serve a stored branding upload (delegates to BrandingFileServer).
     *
     * @param array<string, string> $args
     */
    public function brandingAsset(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $server = new BrandingFileServer($this->settings, $this->brandingAssets());

        return $server->serve($request, $response, $args);
    }

    /**
     * Send a test email to the signed-in administrator's stored
     * address.
     */
    public function sendTestMail(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $gate = $this->requireAdmin($request, $response);
        if ($gate instanceof ResponseInterface) {
            return $gate;
        }

        $values = $this->http->formValues($request);
        $failure = $this->http->requireCsrf($request, $response, $values);
        if ($failure !== null) {
            return $failure;
        }

        $sender = new TestMailSender($this->mailer, $this->accounts, $this->storedEmailLookup);

        return $sender->send($gate->accountId, $response);
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function renderSettings(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $extra = [],
    ): ResponseInterface {
        $reader = new SettingsFormReader($this->settings);

        $saved = $request->getQueryParams()['saved'] ?? '';
        $flash = $saved === 'settings' ? 'Settings saved.' : '';

        return $this->pages->renderPublicPage(
            $request,
            $response,
            'admin/settings.twig',
            array_merge(
                $reader->formData($this->sessionCsrfTokenFromRequest($request)),
                ['client_data' => AdminClientDataStatus::fromEnvironment(dirname(__DIR__, 3))->summary()],
                $flash === '' ? [] : ['flash' => $flash],
                $extra,
            ),
        );
    }

    private function brandingAssets(): BrandingAssets
    {
        return $this->branding ?? BrandingAssets::fromEnvironment();
    }

    private function requireAdmin(
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): SessionRecord|ResponseInterface {
        $record = $this->resolver->resolve($request);
        if ($record === null) {
            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        if (!$this->admins->isAdmin($record->accountId)) {
            return HttpSupport::jsonResponse($response, 403, ['error' => 'admin_required']);
        }

        return $record;
    }

    private function sessionCsrfTokenFromRequest(ServerRequestInterface $request): string
    {
        $value = $request->getCookieParams()[CsrfService::SESSION_CSRF_COOKIE_NAME] ?? null;
        if (is_string($value) && $value !== '') {
            return $value;
        }

        foreach (explode(';', $request->getHeaderLine('Cookie')) as $part) {
            $pair = explode('=', trim($part), 2);
            if (count($pair) === 2
                && trim($pair[0]) === CsrfService::SESSION_CSRF_COOKIE_NAME
                && trim($pair[1]) !== '') {
                return trim($pair[1]);
            }
        }

        return '';
    }
}
