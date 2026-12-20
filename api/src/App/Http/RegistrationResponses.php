<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Http;

use App\Auth\CredentialShapeViolation;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Browser-facing answers for the registration submission.
 *
 * A form post (Accept: text/html) gets the page back with per-field
 * messages, while API posts keep the JSON answers. The success and
 * existing-username answers render the same neutral page, so the form
 * cannot tell a visitor which usernames exist.
 */
final class RegistrationResponses
{
    public function __construct(private readonly ?AuthPageRenderer $pages)
    {
    }

    public function wantsHtml(ServerRequestInterface $request): bool
    {
        return $this->pages !== null
            && str_contains($request->getHeaderLine('Accept'), 'text/html');
    }

    public function accepted(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        if ($this->wantsHtml($request)) {
            return $this->renderer()->renderAuthPage($request, $response, 'auth/register-sent.twig', []);
        }

        return HttpSupport::jsonResponse($response, 201, ['status' => 'ok']);
    }

    /**
     * @param array<string, mixed> $values
     * @param list<CredentialShapeViolation> $violations
     */
    public function shapeFailure(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $values,
        array $violations,
    ): ResponseInterface {
        if (!$this->wantsHtml($request)) {
            return HttpSupport::jsonResponse($response, 400, [
                'error' => 'invalid_credentials_shape',
                'violations' => HttpSupport::violationCodes($violations),
            ]);
        }

        $fieldErrors = [];
        foreach ($violations as $violation) {
            $field = str_starts_with($violation->value, 'username_') ? 'username' : 'password';
            $fieldErrors[$field] ??= self::violationMessage($violation);
        }

        return $this->renderForm(
            $request,
            $response,
            $values,
            $fieldErrors === [] ? ['password' => 'That password cannot be used. Choose another one.'] : $fieldErrors,
        );
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, string> $fieldErrors
     */
    public function renderForm(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $values,
        array $fieldErrors,
        ?string $formError = null,
    ): ResponseInterface {
        $data = [
            'field_errors' => $fieldErrors,
            'values' => [
                'username' => trim(HttpSupport::stringValue($values, 'username')),
                'email' => trim(HttpSupport::stringValue($values, 'email')),
            ],
        ];
        if ($formError !== null) {
            $data['error'] = $formError;
        }

        return $this->renderer()->renderAuthPage($request, $response, 'auth/register.twig', $data);
    }

    private function renderer(): AuthPageRenderer
    {
        // wantsHtml() guarantees the renderer before any call site.
        return $this->pages ?? throw new \LogicException('No page renderer is wired.');
    }

    private static function violationMessage(CredentialShapeViolation $violation): string
    {
        return match ($violation) {
            CredentialShapeViolation::UsernameEmpty => 'Enter a username.',
            CredentialShapeViolation::UsernameTooLong => 'The username is too long. Use 17 characters or fewer.',
            CredentialShapeViolation::UsernameInvalidUtf8 => 'The username has characters that are not allowed.',
            CredentialShapeViolation::UsernameForbiddenCharacter => 'The username cannot contain colons or control characters.',
            CredentialShapeViolation::PasswordEmpty => 'Enter a password.',
            CredentialShapeViolation::PasswordTooShort => 'The password is too short. Use at least 12 characters.',
            CredentialShapeViolation::PasswordTooLong => 'The password is too long. Use 16 characters or fewer.',
            CredentialShapeViolation::PasswordInvalidUtf8 => 'The password has characters that are not allowed.',
            CredentialShapeViolation::PasswordForbiddenCharacter => 'The password cannot contain colons or control characters.',
            CredentialShapeViolation::PasswordBreached => 'That password appears in a known data breach. Choose another one.',
        };
    }
}
