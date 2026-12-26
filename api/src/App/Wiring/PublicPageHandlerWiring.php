<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\App\Wiring;

use App\App\Http\AccessibilityPageHandler;
use App\App\Http\AuthPageRenderer;
use App\App\Http\DownloadsHandler;
use App\App\Http\LicencePageHandler;
use App\App\Http\PrivacyNoticeHandler;
use App\App\Http\ServerCommandsHandler;
use App\App\Http\ServerFeaturesHandler;
use App\App\Http\SitemapHandler;

final readonly class PublicPageHandlerWiring
{
    public function __construct(
        private AuthPageRenderer $pages,
        private string $sourceRepositoryUrl,
        private string $appUrl,
    ) {
    }

    public function privacy(): PrivacyNoticeHandler
    {
        return new PrivacyNoticeHandler($this->pages);
    }

    public function licence(): LicencePageHandler
    {
        return new LicencePageHandler(
            $this->pages,
            $this->sourceRepositoryUrl !== ''
                ? $this->sourceRepositoryUrl
                : 'https://github.com/Aeurias/nadeshiko-cms',
        );
    }

    public function downloads(): DownloadsHandler
    {
        return new DownloadsHandler($this->pages);
    }

    public function features(): ServerFeaturesHandler
    {
        return new ServerFeaturesHandler($this->pages);
    }

    public function commands(): ServerCommandsHandler
    {
        return new ServerCommandsHandler($this->pages);
    }

    public function sitemap(): ?SitemapHandler
    {
        return trim($this->appUrl) !== '' ? new SitemapHandler(trim($this->appUrl)) : null;
    }
}
