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
 * Lazy CSV reader for the WotLK DBC exports shipped with the armory.
 *
 * Each file is a CSV with a header row; the reader mirrors the armory's
 * original DbcManager: camelCased header names, numeric cells cast to
 * int, and an optional per-file field whitelist.
 */
final class ArmoryDbc
{
    /**
     * @var array<string, list<array<string, int|string>>>
     */
    private array $cache = [];

    /**
     * @var array<string, array<int, array<string, int|string>>>
     */
    private array $indexes = [];

    public function __construct(private readonly string $directory)
    {
    }

    /**
     * Every row of a file keyed by one id column, cached on disk so the
     * big exports (Spell is 65,000 rows) are parsed once per machine
     * rather than once per request. The cache lives in the temp
     * directory and is keyed by file mtime, so a replaced export
     * rebuilds it.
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

        $path = $this->directory . DIRECTORY_SEPARATOR . $file;
        // A private cache directory: the serialized index is trusted
        // input on the next request, so keep other users out of it.
        $cacheDir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'nadeshiko-armory-cache';
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0700);
        }
        $cachePath = $cacheDir . DIRECTORY_SEPARATOR
            . sha1($key . '|' . (string) @filemtime($path)) . '.ser';
        if (is_file($cachePath)) {
            $stored = @unserialize((string) @file_get_contents($cachePath), ['allowed_classes' => false]);
            if (self::isRowIndex($stored)) {
                return $this->indexes[$key] = $stored;
            }
        }

        $index = [];
        foreach ($this->rows($file, $fields) as $row) {
            $index[(int) $row[$idField]] = $row;
        }

        $temporary = $cachePath . '.tmp-' . getmypid();
        if (@file_put_contents($temporary, serialize($index)) !== false) {
            @rename($temporary, $cachePath);
        }

        return $this->indexes[$key] = $index;
    }

    /**
     * @phpstan-assert-if-true array<int, array<string, int|string>> $value
     */
    private static function isRowIndex(mixed $value): bool
    {
        if (!is_array($value)) {
            return false;
        }
        foreach ($value as $row) {
            if (!is_array($row)) {
                return false;
            }
        }

        return true;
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

        $path = $this->directory . DIRECTORY_SEPARATOR . $file;
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Missing armory data file: ' . $file);
        }

        $header = fgetcsv($handle, separator: ',', enclosure: '"', escape: '\\');
        if ($header === false) {
            fclose($handle);

            return $this->cache[$key] = [];
        }

        $columns = array_map(
            static fn (?string $name): string => self::camelCase($name ?? ''),
            $header,
        );

        $rows = [];
        while (($cells = fgetcsv($handle, separator: ',', enclosure: '"', escape: '\\')) !== false) {
            $row = [];
            foreach ($columns as $index => $column) {
                if ($fields !== [] && !in_array($column, $fields, true)) {
                    continue;
                }
                $value = $cells[$index] ?? '';
                $row[$column] = is_numeric($value) ? (int) $value : $value;
            }
            $rows[] = $row;
        }

        fclose($handle);

        return $this->cache[$key] = $rows;
    }

    /**
     * camelCase a DBC column header the way the armory does: word
     * boundaries at underscores and case changes, brackets dropped, so
     * 'TabID' is tabId, 'ClassMask' is classMask and 'Name_lang[0]' is
     * nameLang0.
     */
    private static function camelCase(string $name): string
    {
        $name = preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', trim($name)) ?? $name;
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
     * Streams the file and collects only the rows the predicate wants,
     * without caching the whole table: the Spell export alone is tens
     * of thousands of rows, and a page may already hold other tables.
     *
     * @param list<string> $fields
     * @param callable(array<string, int|string>): bool $matches
     *
     * @return list<array<string, int|string>>
     */
    public function findAll(string $file, array $fields, callable $matches): array
    {
        $path = $this->directory . DIRECTORY_SEPARATOR . $file;
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Missing armory data file: ' . $file);
        }

        $header = fgetcsv($handle, separator: ',', enclosure: '"', escape: '\\');
        if ($header === false) {
            fclose($handle);

            return [];
        }

        $columns = array_map(
            static fn (?string $name): string => self::camelCase($name ?? ''),
            $header,
        );

        $rows = [];
        while (($cells = fgetcsv($handle, separator: ',', enclosure: '"', escape: '\\')) !== false) {
            $row = [];
            foreach ($columns as $index => $column) {
                if (!in_array($column, $fields, true)) {
                    continue;
                }
                $value = $cells[$index] ?? '';
                $row[$column] = is_numeric($value) ? (int) $value : $value;
            }
            if ($matches($row)) {
                $rows[] = $row;
            }
        }

        fclose($handle);

        return $rows;
    }
}
