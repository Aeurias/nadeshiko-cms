<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Auth\OAuth\OAuthIdentityRecord;
use App\Auth\OAuth\OAuthIdentityRepositoryInterface;
use App\Session\SessionRecord;
use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Sign-in methods page: one row per enabled provider, showing
 * whether it is linked to the account and offering link or
 * unlink actions.
 *
 * Linking and unlinking both need a fresh step-up (a stepUpAt
 * within 300 seconds). When the step-up is stale the page keeps
 * the rows readable but replaces the actions with a prompt that
 * sends the visitor to /profile/step-up first. Identities linked
 * to providers that have since been disabled stay listed so they
 * can still be removed.
 */
final class ProfileSignInMethodsHandler
{
    private const int STEP_UP_WINDOW_SECONDS = 300;

    /** @var array<string, string> */
    private const array PROVIDER_NAMES = [
        'google' => 'Google',
        'github' => 'GitHub',
        'discord' => 'Discord',
        'steam' => 'Steam',
        'facebook' => 'Facebook',
        'x' => 'X',
        'linkedin' => 'LinkedIn',
        'gitlab' => 'GitLab',
        'bitbucket' => 'Bitbucket',
        'slack' => 'Slack',
        'authentik' => 'Authentik',
    ];

    /**
     * @param null|Closure(): list<string> $enabledProvidersProvider
     */
    public function __construct(
        private readonly ProfileSessionResolver $resolver,
        private readonly OAuthIdentityRepositoryInterface $identities,
        private readonly AuthPageRenderer $pages,
        private readonly ?Closure $enabledProvidersProvider = null,
    ) {
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $current = $this->resolver->resolve($request);
        if ($current === null) {
            return HttpSupport::jsonResponse($response, 401, ['error' => 'authentication_required']);
        }

        $linked = [];
        foreach ($this->identities->listForAccount($current->accountId) as $record) {
            $linked[$record->provider] = $record;
        }

        $providers = [];
        foreach ($this->enabledProviders() as $key) {
            $providers[] = $this->row($key, $linked[$key] ?? null);
            unset($linked[$key]);
        }

        foreach ($linked as $key => $record) {
            $providers[] = $this->row($key, $record, false);
        }

        $errorCode = $request->getQueryParams()['error'] ?? '';
        $errors = [
            'step_up_required' => 'Your confirmation expired. Confirm it is you, then try again.',
            'oauth_not_linked' => 'That provider was not linked to your account.',
            'csrf_failed' => 'This page has gone stale. Reload the page, then try again.',
        ];

        return $this->pages->renderPublicPage($request, $response, 'profile/sign-in-methods.twig', [
            'providers' => $providers,
            'csrf_token' => ProfileSessionSupport::csrfTokenFromRequest($request),
            'step_up_fresh' => $this->hasFreshStepUp($current),
            'error' => is_string($errorCode) ? ($errors[$errorCode] ?? '') : '',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $key, ?OAuthIdentityRecord $record, bool $enabled = true): array
    {
        return [
            'key' => $key,
            'name' => self::PROVIDER_NAMES[$key] ?? ucfirst($key),
            'start_url' => !$enabled ? '' : ($key === 'steam' ? '/auth/oauth/steam/start' : '/auth/oauth/' . $key),
            'linked' => $record !== null,
            'email' => $record?->email,
            'linked_at' => $record === null ? '' : ProfileSessionSupport::formatUtc($record->createdAt),
            'last_login_at' => $record?->lastLoginAt === null
                ? ''
                : ProfileSessionSupport::formatUtc($record->lastLoginAt),
        ];
    }

    /**
     * @return list<string>
     */
    private function enabledProviders(): array
    {
        return $this->enabledProvidersProvider === null ? [] : ($this->enabledProvidersProvider)();
    }

    private function hasFreshStepUp(SessionRecord $current): bool
    {
        if ($current->stepUpAt === null) {
            return false;
        }

        $ageSeconds = $current->lastActivityAt->getTimestamp() - $current->stepUpAt->getTimestamp();

        return $ageSeconds >= 0 && $ageSeconds <= self::STEP_UP_WINDOW_SECONDS;
    }
}
