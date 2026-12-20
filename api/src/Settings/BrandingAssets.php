<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Settings;

use Closure;
use InvalidArgumentException;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Validates and stores the admin-uploaded branding assets.
 *
 * The kind allowlist is closed: a wordmark font, an optional PNG
 * wordmark and the tab icon. Every upload is checked by extension,
 * magic bytes, declared content type and a 512 KB size cap before it
 * is stored. Storage always uses a fixed base name per kind plus the
 * validated extension, never the client filename, so a request can
 * never choose the stored path.
 *
 * Files live outside the public document root in the directory named
 * by BRANDING_DIR (a writable volume in production). When the
 * variable is empty the default is api/var/branding, which is local
 * development only because the production root filesystem is
 * read-only.
 *
 * Reset deletes every extension variant of a kind, so a later upload
 * with a different extension cannot leave the old file behind.
 */
final class BrandingAssets
{
    public const KIND_WORDMARK_FONT = 'wordmark_font';

    public const KIND_WORDMARK_IMAGE = 'wordmark_image';

    public const KIND_FAVICON = 'favicon';

    public const SETTING_PREFIX = 'branding.';

    public const DEFAULT_DIRECTORY = __DIR__ . '/../../var/branding';

    /**
     * @var array<string, array{
     *     base: string,
     *     label: string,
     *     extensions: list<string>,
     *     contentTypes: list<string>
     * }>
     */
    private const KINDS = [
        self::KIND_WORDMARK_FONT => [
            'base' => 'wordmark-font',
            'label' => 'Wordmark font',
            'extensions' => ['woff2', 'woff', 'ttf', 'otf'],
            'contentTypes' => [
                'font/woff2',
                'font/woff',
                'font/ttf',
                'font/otf',
                'application/font-woff',
                'application/font-sfnt',
                'application/x-font-woff',
                'application/x-font-ttf',
                'application/x-font-otf',
                'application/octet-stream',
            ],
        ],
        self::KIND_WORDMARK_IMAGE => [
            'base' => 'wordmark-image',
            'label' => 'Wordmark image',
            'extensions' => ['png'],
            'contentTypes' => ['image/png', 'application/octet-stream'],
        ],
        self::KIND_FAVICON => [
            'base' => 'favicon',
            'label' => 'Tab icon',
            'extensions' => ['ico', 'png'],
            'contentTypes' => [
                'image/x-icon',
                'image/vnd.microsoft.icon',
                'image/png',
                'application/octet-stream',
            ],
        ],
    ];

    public function __construct(private readonly string $directory)
    {
        if (trim($directory) === '') {
            throw new InvalidArgumentException('The branding directory must not be empty.');
        }
    }

    /**
     * Build from BRANDING_DIR, falling back to the documented var path.
     *
     * @param null|Closure(string): string $environmentValue
     */
    public static function fromEnvironment(?Closure $environmentValue = null): self
    {
        $value = $environmentValue !== null ? $environmentValue('BRANDING_DIR') : getenv('BRANDING_DIR');
        $directory = is_string($value) ? trim($value) : '';

        return new self($directory === '' ? self::DEFAULT_DIRECTORY : $directory);
    }

    /**
     * @return list<string>
     */
    public static function kinds(): array
    {
        return array_keys(self::KINDS);
    }

    public static function isKind(string $kind): bool
    {
        return isset(self::KINDS[$kind]);
    }

    public static function settingKey(string $kind): string
    {
        self::kindMeta($kind);

        return self::SETTING_PREFIX . $kind;
    }

    public static function label(string $kind): string
    {
        return self::kindMeta($kind)['label'];
    }

    public function directory(): string
    {
        return $this->directory;
    }

    /**
     * Validate one upload and store it under its fixed kind name.
     *
     * Returns the stored relative path for the setting. Any rejected
     * upload throws InvalidArgumentException with a message safe to
     * show to the administrator; nothing is written in that case.
     */
    public function store(string $kind, UploadedFileInterface $file): string
    {
        $meta = self::kindMeta($kind);
        $label = $meta['label'];

        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException($label . ' could not be uploaded. Try again.');
        }

        $extension = strtolower(pathinfo($file->getClientFilename() ?? '', PATHINFO_EXTENSION));
        if ($extension === '' || !in_array($extension, $meta['extensions'], true)) {
            throw new InvalidArgumentException(
                $label . ' must be one of: ' . implode(', ', $meta['extensions']) . '.',
            );
        }

        $declaredType = BrandingFileInspector::clientMediaType($file);
        if ($declaredType !== '' && !in_array($declaredType, $meta['contentTypes'], true)) {
            throw new InvalidArgumentException($label . ' has an unsupported content type.');
        }

        $contents = BrandingFileInspector::readCapped($file, $label);
        if (BrandingFileInspector::detectedExtension($contents) !== $extension) {
            throw new InvalidArgumentException($label . ' content does not match its file extension.');
        }

        $this->ensureDirectory();
        $basename = $meta['base'] . '.' . $extension;
        $temporary = $this->directory . '/.upload-' . bin2hex(random_bytes(8));
        $file->moveTo($temporary);

        try {
            $this->deleteKindFiles($kind);
            if (!rename($temporary, $this->directory . '/' . $basename)) {
                throw new InvalidArgumentException($label . ' could not be stored.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }

        return $basename;
    }

    /**
     * Delete every stored variant of one kind.
     */
    public function reset(string $kind): void
    {
        self::kindMeta($kind);
        $this->deleteKindFiles($kind);
    }

    /**
     * Resolve a stored relative path to a real file inside the
     * branding directory, or null when it is absent, foreign or
     * escapes the directory.
     */
    public function absolutePath(string $kind, string $storedPath): ?string
    {
        $meta = self::kindMeta($kind);
        if ($storedPath === '' || $storedPath !== basename($storedPath)) {
            return null;
        }

        $allowed = [];
        foreach ($meta['extensions'] as $extension) {
            $allowed[] = $meta['base'] . '.' . $extension;
        }
        if (!in_array($storedPath, $allowed, true)) {
            return null;
        }

        $path = $this->directory . '/' . $storedPath;
        if (!is_file($path)) {
            return null;
        }

        $realPath = realpath($path);
        $realDirectory = realpath($this->directory);
        if ($realPath === false || $realDirectory === false) {
            return null;
        }

        if (!str_starts_with($realPath, $realDirectory . DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $realPath;
    }

    /**
     * @return array{base: string, label: string, extensions: list<string>, contentTypes: list<string>}
     */
    private static function kindMeta(string $kind): array
    {
        if (!isset(self::KINDS[$kind])) {
            throw new InvalidArgumentException('Unknown branding asset kind.');
        }

        return self::KINDS[$kind];
    }

    private function ensureDirectory(): void
    {
        if (is_dir($this->directory)) {
            return;
        }

        if (!mkdir($this->directory, 0750, true) && !is_dir($this->directory)) {
            throw new InvalidArgumentException('The branding upload directory could not be created.');
        }
    }

    private function deleteKindFiles(string $kind): void
    {
        $meta = self::kindMeta($kind);
        foreach ($meta['extensions'] as $extension) {
            $path = $this->directory . '/' . $meta['base'] . '.' . $extension;
            if (is_file($path) && !unlink($path)) {
                throw new InvalidArgumentException('The stored branding asset could not be removed.');
            }
        }
    }
}
