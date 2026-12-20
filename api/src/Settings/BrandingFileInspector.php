<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Settings;

use InvalidArgumentException;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Byte-level checks for uploaded branding files: the size cap, the
 * magic-byte signatures that decide the real file type, and the
 * content type served back for a stored file. Kept apart from
 * BrandingAssets so each class stays small and single-purpose.
 */
final class BrandingFileInspector
{
    public const MAX_BYTES = 524288;

    /**
     * @var array<string, array{magic: list<string>, contentType: string}>
     */
    private const SIGNATURES = [
        'woff2' => ['magic' => ["wOF2"], 'contentType' => 'font/woff2'],
        'woff' => ['magic' => ["wOFF"], 'contentType' => 'font/woff'],
        'ttf' => ['magic' => ["\x00\x01\x00\x00", 'true'], 'contentType' => 'font/ttf'],
        'otf' => ['magic' => ['OTTO'], 'contentType' => 'font/otf'],
        'png' => ['magic' => ["\x89PNG\r\n\x1a\n"], 'contentType' => 'image/png'],
        'ico' => ['magic' => ["\x00\x00\x01\x00"], 'contentType' => 'image/x-icon'],
    ];

    /**
     * The extension of a stored path, or '' when it is unknown.
     */
    public static function extension(string $storedPath): string
    {
        return strtolower(pathinfo($storedPath, PATHINFO_EXTENSION));
    }

    public static function contentType(string $storedPath): string
    {
        $extension = self::extension($storedPath);

        return self::SIGNATURES[$extension]['contentType'] ?? 'application/octet-stream';
    }

    public static function clientMediaType(UploadedFileInterface $file): string
    {
        $type = $file->getClientMediaType();
        if ($type === null) {
            return '';
        }

        $parts = explode(';', strtolower($type));

        return trim($parts[0]);
    }

    public static function readCapped(UploadedFileInterface $file, string $label): string
    {
        $declaredSize = $file->getSize();
        if ($declaredSize !== null && $declaredSize > self::MAX_BYTES) {
            throw new InvalidArgumentException($label . ' must be 512 KB or smaller.');
        }

        $stream = $file->getStream();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        $contents = '';
        while (strlen($contents) <= self::MAX_BYTES && !$stream->eof()) {
            $chunk = $stream->read(self::MAX_BYTES + 1 - strlen($contents));
            if ($chunk === '') {
                break;
            }

            $contents .= $chunk;
        }

        if ($contents === '' || strlen($contents) > self::MAX_BYTES) {
            throw new InvalidArgumentException($label . ' must be 512 KB or smaller.');
        }

        return $contents;
    }

    public static function detectedExtension(string $contents): ?string
    {
        foreach (self::SIGNATURES as $extension => $signature) {
            foreach ($signature['magic'] as $magic) {
                if (str_starts_with($contents, $magic)) {
                    return $extension;
                }
            }
        }

        return null;
    }
}
