<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Armory;

use RuntimeException;

/**
 * Lazy CSV reader for the WotLK DBC exports shipped with the armory:
 * camelCased headers, numeric cells cast to int, optional field whitelist.
 */
final class ArmoryDbc
{
    private const CACHE_LIFETIME = 604800;
    private const CACHE_DIRECTORY = 'nadeshiko-armory-cache';

    /**
     * @var array<string, list<array<string, int|string>>>
     */
    private array $cache = [];
    /**
     * @var array<string, array<int, array<string, int|string>>>
     */
    private array $indexes = [];

    public function __construct(
        private readonly string $directory,
        private readonly ?string $cacheDirectory = null,
    ) {
    }

    /**
     * Rows keyed by one id column, cached on disk so the big exports are parsed
     * once per machine. The cache is keyed by path, mtime and size; last id wins.
     *
     * @param list<string> $fields
     *
     * @return array<int, array<string, int|string>>
     */
    public function indexById(string $file, array $fields, string $idField = 'id'): array
    {
        $key = $file . '|' . implode(',', $fields) . '|' . $idField;
        if (isset($this->indexes[$key])) {
            return $this->indexes[$key];
        }

        $cachePath = $this->cachePath($this->directory . DIRECTORY_SEPARATOR . $file, $key);
        if ($cachePath !== null && ($stored = $this->readCache($cachePath)) !== null) {
            return $this->indexes[$key] = $stored;
        }

        if (!in_array($idField, $this->header($file), true)) {
            throw new RuntimeException(sprintf('Armory data file %s is missing the %s column.', $file, $idField));
        }

        $requested = $fields === [] || in_array($idField, $fields, true) ? $fields : [...$fields, $idField];
        $index = [];
        foreach ($this->rows($file, $requested) as $row) {
            $id = (int) $row[$idField];
            if ($requested !== $fields) {
                unset($row[$idField]);
            }
            $index[$id] = $row;
        }

        if ($cachePath !== null) {
            $this->writeCache($cachePath, $index);
        }

        return $this->indexes[$key] = $index;
    }

    /**
     * @param list<string> $fields
     *
     * @return list<array<string, int|string>>
     */
    public function rows(string $file, array $fields = []): array
    {
        $key = $file . '|' . implode(',', $fields);
        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }

        $columns = $this->header($file);
        $handle = $this->open($file);
        fgetcsv($handle, separator: ',', enclosure: '"', escape: '');

        $rows = [];
        while (($cells = fgetcsv($handle, separator: ',', enclosure: '"', escape: '')) !== false) {
            $row = [];
            foreach ($columns as $index => $column) {
                if ($fields === [] || in_array($column, $fields, true)) {
                    $value = $cells[$index] ?? '';
                    $row[$column] = is_numeric($value) ? (int) $value : $value;
                }
            }
            $rows[] = $row;
        }

        fclose($handle);

        return $this->cache[$key] = $rows;
    }

    /**
     * camelCase a DBC header: word boundaries at underscores and case
     * changes, brackets dropped, so 'Name_lang[0]' is nameLang0. A UTF-8
     * BOM is stripped.
     */
    private static function camelCase(string $name): string
    {
        $name = trim($name);
        $name = str_starts_with($name, "\u{FEFF}") ? substr($name, 3) : $name;
        $name = preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $name) ?? $name;
        $parts = explode('_', strtolower($name));
        $camel = array_shift($parts);
        foreach ($parts as $part) {
            $camel .= ucfirst($part);
        }

        return str_replace(['[', ']'], '', $camel);
    }

    /**
     * @return array<string, int|string>|null
     */
    public function find(string $file, callable $matches): ?array
    {
        foreach ($this->rows($file) as $row) {
            if ($matches($row)) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Streams the file and keeps only matching rows, without caching the whole table.
     *
     * @param list<string> $fields
     * @param callable(array<string, int|string>): bool $matches
     *
     * @return list<array<string, int|string>>
     */
    public function findAll(string $file, array $fields, callable $matches): array
    {
        $columns = $this->header($file);
        $handle = $this->open($file);
        fgetcsv($handle, separator: ',', enclosure: '"', escape: '');

        $rows = [];
        while (($cells = fgetcsv($handle, separator: ',', enclosure: '"', escape: '')) !== false) {
            $row = [];
            foreach ($columns as $index => $column) {
                if (in_array($column, $fields, true)) {
                    $value = $cells[$index] ?? '';
                    $row[$column] = is_numeric($value) ? (int) $value : $value;
                }
            }
            if ($matches($row)) {
                $rows[] = $row;
            }
        }

        fclose($handle);

        return $rows;
    }

    /**
     * @return resource
     */
    private function open(string $file)
    {
        $handle = @fopen($this->directory . DIRECTORY_SEPARATOR . $file, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Missing armory data file: ' . $file);
        }

        return $handle;
    }

    /**
     * @return list<string>
     */
    private function header(string $file): array
    {
        $handle = $this->open($file);
        $header = fgetcsv($handle, separator: ',', enclosure: '"', escape: '');
        fclose($handle);

        return $header === false ? [] : array_map(
            static fn (?string $name): string => self::camelCase($name ?? ''),
            $header,
        );
    }

    private function cachePath(string $path, string $key): ?string
    {
        $cacheDir = $this->cacheDirectory
            ?? rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . self::CACHE_DIRECTORY;
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0700);
        }
        clearstatcache(true, $cacheDir);
        $dirStat = @stat($cacheDir);
        $currentUser = function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
        if (!is_dir($cacheDir) || is_link($cacheDir) || $dirStat === false
            || $dirStat['uid'] !== $currentUser || ($dirStat['mode'] & 0077) !== 0) {
            return null;
        }

        clearstatcache(true, $path);
        $stat = @stat($path);

        return $stat === false ? null : $cacheDir . DIRECTORY_SEPARATOR . sha1($key . '|' . $path . '|' . $stat['mtime'] . '|' . $stat['size']) . '.ser';
    }

    /**
     * @return array<int, array<string, int|string>>|null
     */
    private function readCache(string $cachePath): ?array
    {
        if (!is_file($cachePath) || is_link($cachePath)) {
            return null;
        }

        $contents = @file_get_contents($cachePath);
        $stored = $contents === false ? false : @unserialize($contents, ['allowed_classes' => false]);

        return self::isRowIndex($stored) ? $stored : null;
    }

    /**
     * @param array<int, array<string, int|string>> $index
     */
    private function writeCache(string $cachePath, array $index): void
    {
        $files = glob(dirname($cachePath) . DIRECTORY_SEPARATOR . '*.ser');
        $expiry = time() - self::CACHE_LIFETIME;
        foreach ($files === false ? [] : $files as $file) {
            $mtime = @filemtime($file);
            if ($mtime !== false && $mtime < $expiry) {
                @unlink($file);
            }
        }

        $temporary = $cachePath . '.tmp-' . getmypid() . '-' . bin2hex(random_bytes(8));
        if (@file_put_contents($temporary, serialize($index)) === false) {
            return;
        }
        @chmod($temporary, 0600);
        if (is_file($cachePath) && !is_link($cachePath)) {
            @unlink($cachePath);
        }
        if (!@rename($temporary, $cachePath)) {
            @unlink($temporary);
        }
    }

    /**
     * Spot-check the shape instead of walking every row, so cache hits stay
     * O(1): the payload is our own and the first row rejects corruption.
     *
     * @phpstan-assert-if-true array<int, array<string, int|string>> $value
     */
    private static function isRowIndex(mixed $value): bool
    {
        if (!is_array($value)) {
            return false;
        }
        if ($value === []) {
            return true;
        }

        $key = array_key_first($value);
        if (!is_int($key) || !is_array($row = $value[$key])) {
            return false;
        }

        foreach ($row as $cell) {
            if (!is_int($cell) && !is_string($cell)) {
                return false;
            }
        }

        return true;
    }
}
