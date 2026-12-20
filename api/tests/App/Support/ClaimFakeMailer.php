<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\App\Support;

use App\App\Http\AuthHandlers;
use App\App\Wiring\AuthHandlerDependencies;
use App\App\Wiring\RouteHandlers;
use App\App\Http\AuthPageRenderer;
use App\App\Http\ClaimHandler;
use App\App\Http\HttpSupport;
use App\App\Http\LoginHandler;
use App\App\Http\ProfileSessionResolver;
use App\App\Http\RegisterHandler;
use App\App\Routes;
use App\Auth\AccountRepositoryInterface;
use App\Auth\CmsAccountRecord;
use App\Auth\CmsAccountRepositoryInterface;
use App\Auth\CmsAccountSource;
use App\Auth\GameAccountRecord;
use App\Auth\PasswordPolicy;
use App\Auth\Srp6Verifier;
use App\Auth\TokenPurpose;
use App\Auth\TokenRecord;
use App\Auth\TokenRepositoryInterface;
use App\Auth\TokenService;
use App\Auth\TurnstileVerificationResult;
use App\Auth\TurnstileVerifierInterface;
use App\Mail\EmailTokenLinkFactory;
use App\Mail\MailDeliveryException;
use App\Mail\MailerInterface;
use App\Mail\OutgoingEmail;
use App\Session\CreatedSession;
use App\Session\CsrfService;
use App\Session\SessionRecord;
use App\Session\SessionService;
use App\Tests\Auth\InMemorySessionRepository;
use Closure;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App as SlimApplication;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Recording mailer fake for handler tests.
 */
final class ClaimFakeMailer implements MailerInterface
{
    /** @var list<OutgoingEmail> */
    public array $sent = [];

    public bool $throwsOnSend = false;

    public function send(OutgoingEmail $email): void
    {
        if ($this->throwsOnSend) {
            throw new MailDeliveryException('Fake mail delivery failed.');
        }

        $this->sent[] = $email;
    }
}
