<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Settings;

use App\Settings\BrandingAssets;
use App\Settings\BrandingFileInspector;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Slim\Psr7\UploadedFile;

final class BrandingAssetsTest extends TestCase
{
    private string $directory;

    private BrandingAssets $assets;

    /**
     * @var list<string>
     */
    private array $uploadedPaths = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/nadeshiko-branding-test-' . bin2hex(random_bytes(8));
        $this->assets = new BrandingAssets($this->directory);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->directory);
        foreach ($this->uploadedPaths as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function testEachKindStoresItsFixedNameAndReturnsIt(): void
    {
        $cases = [
            [BrandingAssets::KIND_WORDMARK_FONT, 'whatever.woff2', self::woff2(), 'font/woff2', 'wordmark-font.woff2'],
            [BrandingAssets::KIND_WORDMARK_IMAGE, 'logo.png', self::png(), 'image/png', 'wordmark-image.png'],
            [BrandingAssets::KIND_FAVICON, 'tab.ico', self::ico(), 'image/x-icon', 'favicon.ico'],
        ];

        foreach ($cases as [$kind, $filename, $contents, $type, $expected]) {
            $stored = $this->assets->store($kind, $this->uploaded($filename, $contents, $type));

            self::assertSame($expected, $stored, $kind);
            self::assertFileExists($this->directory . '/' . $expected, $kind);
            self::assertSame($contents, (string) file_get_contents($this->directory . '/' . $expected));
        }
    }

    public function testTheClientFilenameAndPathAreNeverUsed(): void
    {
        $stored = $this->assets->store(
            BrandingAssets::KIND_WORDMARK_FONT,
            $this->uploaded('../../evil.woff2', self::woff2(), 'font/woff2'),
        );

        self::assertSame('wordmark-font.woff2', $stored);
        self::assertFileDoesNotExist($this->directory . '/evil.woff2');
        self::assertFileDoesNotExist(dirname($this->directory) . '/evil.woff2');
    }

    public function testMagicBytesMustMatchTheExtensionEvenWhenTheExtensionIsAllowed(): void
    {
        $cases = [
            [BrandingAssets::KIND_WORDMARK_FONT, 'fake.woff2', self::woff(), 'font/woff2'],
            [BrandingAssets::KIND_FAVICON, 'fake.png', self::ico(), 'image/png'],
            [BrandingAssets::KIND_FAVICON, 'fake.ico', self::png(), 'image/x-icon'],
            [BrandingAssets::KIND_WORDMARK_IMAGE, 'fake.png', self::woff2(), 'image/png'],
        ];

        foreach ($cases as [$kind, $filename, $contents, $type]) {
            try {
                $this->assets->store($kind, $this->uploaded($filename, $contents, $type));
                self::fail('A mismatched magic byte sequence must be rejected: ' . $filename);
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('does not match', $exception->getMessage());
            }
        }
    }

    public function testAnOversizedUploadIsRejected(): void
    {
        $contents = 'wOF2' . str_repeat("\x00", BrandingFileInspector::MAX_BYTES);

        $this->expectException(InvalidArgumentException::class);
        $this->assets->store(
            BrandingAssets::KIND_WORDMARK_FONT,
            $this->uploaded('big.woff2', $contents, 'font/woff2'),
        );
    }

    public function testAnUploadAtTheSizeCapIsAccepted(): void
    {
        $contents = 'wOF2' . str_repeat("\x00", BrandingFileInspector::MAX_BYTES - 4);

        $stored = $this->assets->store(
            BrandingAssets::KIND_WORDMARK_FONT,
            $this->uploaded('exact.woff2', $contents, 'font/woff2'),
        );

        self::assertSame('wordmark-font.woff2', $stored);
    }

    public function testAContentTypeOutsideTheKindIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->assets->store(
            BrandingAssets::KIND_WORDMARK_FONT,
            $this->uploaded('font.woff2', self::woff2(), 'text/html'),
        );
    }

    public function testResetDeletesEveryExtensionVariantOfAKind(): void
    {
        $this->assets->store(BrandingAssets::KIND_WORDMARK_FONT, $this->uploaded('one.woff2', self::woff2(), 'font/woff2'));
        self::assertFileExists($this->directory . '/wordmark-font.woff2');

        $this->assets->store(BrandingAssets::KIND_WORDMARK_FONT, $this->uploaded('two.ttf', self::ttf(), 'font/ttf'));
        self::assertFileDoesNotExist($this->directory . '/wordmark-font.woff2');
        self::assertFileExists($this->directory . '/wordmark-font.ttf');

        $this->assets->reset(BrandingAssets::KIND_WORDMARK_FONT);

        self::assertFileDoesNotExist($this->directory . '/wordmark-font.ttf');
    }

    public function testUnknownKindsAreRejectedEverywhere(): void
    {
        foreach ([
            fn (): string => BrandingAssets::settingKey('shell'),
            fn (): string => BrandingAssets::label('shell'),
            fn (): string => $this->assets->store('shell', $this->uploaded('x.png', self::png(), 'image/png')),
            function (): void {
                $this->assets->reset('shell');
            },
        ] as $action) {
            try {
                $action();
                self::fail('An unknown branding kind must be rejected.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Unknown branding asset kind.', $exception->getMessage());
            }
        }
    }

    public function testAbsolutePathOnlyResolvesFixedNamesInsideTheDirectory(): void
    {
        $this->assets->store(BrandingAssets::KIND_FAVICON, $this->uploaded('tab.ico', self::ico(), 'image/x-icon'));

        self::assertNotNull($this->assets->absolutePath(BrandingAssets::KIND_FAVICON, 'favicon.ico'));
        self::assertNull($this->assets->absolutePath(BrandingAssets::KIND_FAVICON, '../favicon.ico'));
        self::assertNull($this->assets->absolutePath(BrandingAssets::KIND_FAVICON, 'wordmark-font.woff2'));
        self::assertNull($this->assets->absolutePath(BrandingAssets::KIND_FAVICON, 'missing.ico'));
        self::assertNull($this->assets->absolutePath(BrandingAssets::KIND_FAVICON, ''));
    }

    public function testContentTypeFollowsTheStoredExtension(): void
    {
        self::assertSame('font/woff2', BrandingFileInspector::contentType('wordmark-font.woff2'));
        self::assertSame('image/png', BrandingFileInspector::contentType('favicon.png'));
        self::assertSame('image/x-icon', BrandingFileInspector::contentType('favicon.ico'));
        self::assertSame('application/octet-stream', BrandingFileInspector::contentType('unknown.bin'));
    }

    public function testFromEnvironmentUsesBrandingDirAndFallsBackToVar(): void
    {
        $directory = $this->directory;
        $configured = BrandingAssets::fromEnvironment(
            static fn (string $name): string => $name === 'BRANDING_DIR' ? $directory : '',
        );
        self::assertSame($directory, $configured->directory());

        $fallback = BrandingAssets::fromEnvironment(static fn (string $name): string => '');
        self::assertSame(BrandingAssets::DEFAULT_DIRECTORY, $fallback->directory());
        self::assertStringEndsWith('/var/branding', str_replace('\\', '/', $fallback->directory()));
    }

    private function uploaded(string $filename, string $contents, ?string $clientMediaType): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'branding-unit-');
        if ($path === false) {
            throw new RuntimeException('A temporary upload file could not be created.');
        }

        file_put_contents($path, $contents);
        $this->uploadedPaths[] = $path;

        return new UploadedFile($path, $filename, $clientMediaType, strlen($contents));
    }

    private static function woff2(): string
    {
        return 'wOF2' . str_repeat("\x00", 16);
    }

    private static function woff(): string
    {
        return 'wOFF' . str_repeat("\x00", 16);
    }

    private static function ttf(): string
    {
        return "\x00\x01\x00\x00" . str_repeat("\x00", 16);
    }

    private static function png(): string
    {
        return "\x89PNG\r\n\x1a\n" . str_repeat("\x00", 16);
    }

    private static function ico(): string
    {
        return "\x00\x00\x01\x00" . str_repeat("\x00", 16);
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $entries = scandir($directory);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path)) {
                $this->removeDirectory($path);
                continue;
            }

            if (is_file($path)) {
                unlink($path);
            }
        }

        rmdir($directory);
    }
}
