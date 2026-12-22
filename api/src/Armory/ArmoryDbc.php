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
    /**
     * @var array<string, list<array<string, int|string>>>
     */
    private array $cache = [];
    /**
     * @var array<string, array<int, array<string, int|string>>>
     */
    private array $indexes = [];

    private readonly ArmoryDbcCache $diskCache;

    public function __construct(
        private readonly string $directory,
        ?string $cacheDirectory = null,
    ) {
        $this->diskCache = new ArmoryDbcCache($cacheDirectory);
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

        $cachePath = $this->diskCache->path($this->directory . DIRECTORY_SEPARATOR . $file, $key);
        if ($cachePath !== null && ($stored = $this->diskCache->read($cachePath)) !== null) {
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
            $this->diskCache->write($cachePath, $index);
        }

        unset($this->cache[$file . '|' . implode(',', $requested)]);

        return $this->indexes[$key] = $index;
    }

    /**
     * Rows for a small set of ids, cached on disk under a key that names
     * the ids, so a page that needs a handful of spells or items never
     * loads the whole table into memory.
     *
     * @param list<string> $fields
     * @param list<int> $ids
     *
     * @return array<int, array<string, int|string>>
     */
    public function rowsById(string $file, array $fields, array $ids, string $idField = 'id'): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        sort($ids);
        $key = $file . '|subset|' . implode(',', $fields) . '|' . $idField . '|' . implode(',', $ids);
        if (isset($this->indexes[$key])) {
            return $this->indexes[$key];
        }

        $requested = in_array($idField, $fields, true) ? $fields : [...$fields, $idField];
        $cachePath = $this->diskCache->path($this->directory . DIRECTORY_SEPARATOR . $file, $key);
        if ($cachePath !== null && ($stored = $this->diskCache->read($cachePath)) !== null) {
            return $this->indexes[$key] = $stored;
        }

        if (!in_array($idField, $this->header($file), true)) {
            throw new RuntimeException(sprintf('Armory data file %s is missing the %s column.', $file, $idField));
        }

        $wanted = array_fill_keys($ids, true);
        $index = [];
        foreach ($this->findAll(
            $file,
            $requested,
            static fn (array $row): bool => isset($wanted[(int) ($row[$idField] ?? 0)]),
        ) as $row) {
            $id = (int) $row[$idField];
            if ($requested !== $fields) {
                unset($row[$idField]);
            }
            $index[$id] = $row;
        }

        if ($cachePath !== null) {
            $this->diskCache->write($cachePath, $index);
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

}
