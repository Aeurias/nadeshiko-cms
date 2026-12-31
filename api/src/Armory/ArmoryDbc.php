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
 * Lazy DBC CSV reader. Headers camelCased, numeric cells cast,
 * fields whitelisted. Tables are huge; loading one whole into
 * memory for a single spell lookup is how you OOM a FPM worker.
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
    /**
     * @var array<string, list<string>>
     */
    private array $headers = [];

    private readonly ArmoryDbcCache $diskCache;

    public function __construct(
        private readonly string $directory,
        ?string $cacheDirectory = null,
    ) {
        $this->diskCache = new ArmoryDbcCache($cacheDirectory);
    }

    /**
     * Handful of ids, disk-cached under a key naming those ids.
     * Whole-table loads belong in CLI jobs, not page requests.
     * Duplicate id in the list? Last one wins. Fine.
     *
     * @param list<string> $fields
     * @param list<int> $ids
     *
     * @return array<int, array<string, int|string>>
     */
    public function rowsById(string $file, array $fields, array $ids, string $idField = 'id'): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        sort($ids);
        if ($ids === []) {
            return [];
        }
        $key = $file . '|subset|' . implode(',', $fields) . '|' . $idField . '|' . implode(',', $ids);
        if (isset($this->indexes[$key])) {
            return $this->indexes[$key];
        }

        $requested = in_array($idField, $fields, true) ? $fields : [...$fields, $idField];
        $csvPath = $this->directory . DIRECTORY_SEPARATOR . $file;
        // Key on the fields the caller asked for, not $requested: the
        // stored row shape differs when the id column is stripped, so
        // ['name'] and ['name', 'id'] must never share an entry.
        $rowKey = 'row|' . implode(',', $fields) . '|' . $idField . '|';

        $index = [];
        $missing = [];
        foreach ($ids as $id) {
            $cached = $this->cachedRow($csvPath, $rowKey, $id);
            if ($cached['miss']) {
                $missing[] = $id;
            } elseif ($cached['row'] !== null) {
                $index[$id] = $cached['row'];
            }
        }

        if ($missing !== []) {
            $found = $this->scanMissingRows($file, $requested, $fields, $idField, $missing);
            $index = $this->storeMissingRows($missing, $found, $index, $csvPath, $rowKey);
        }

        return $this->indexes[$key] = $index;
    }

    /**
     * One cached row: a miss means the CSV must be scanned, a null
     * row with miss=false is a cached negative (the id is absent).
     * @return array{miss: bool, row: ?array<string, int|string>}
     */
    private function cachedRow(string $csvPath, string $rowKey, int $id): array
    {
        $cachePath = $this->diskCache->path($csvPath, $rowKey . $id);
        $stored = $cachePath === null ? null : $this->diskCache->read($cachePath);
        if ($stored === null) {
            return ['miss' => true, 'row' => null];
        }
        if ($stored === []) {
            return ['miss' => false, 'row' => null];
        }

        return isset($stored[$id])
            ? ['miss' => false, 'row' => $stored[$id]]
            : ['miss' => true, 'row' => null];
    }

    /**
     * Scan the CSV once for every missing id, stripping the id
     * column when the caller did not ask for it.
     * @param list<string> $requested
     * @param list<string> $fields
     * @param list<int>    $missing
     * @return array<int, array<string, int|string>>
     */
    private function scanMissingRows(string $file, array $requested, array $fields, string $idField, array $missing): array
    {
        if (!in_array($idField, $this->header($file), true)) {
            throw new RuntimeException(sprintf('Armory data file %s is missing the %s column.', $file, $idField));
        }

        $wanted = array_fill_keys($missing, true);
        $found = [];
        foreach ($this->findAll(
            $file,
            $requested,
            static fn (array $row): bool => isset($wanted[(int) ($row[$idField] ?? 0)]),
        ) as $row) {
            $id = (int) $row[$idField];
            if ($requested !== $fields) {
                unset($row[$idField]);
            }
            $found[$id] = $row;
        }

        return $found;
    }

    /**
     * Cache every scanned row (absent ids as negative entries) and
     * merge the found rows into the index. Pruning runs once.
     * @param list<int>                               $missing
     * @param array<int, array<string, int|string>> $found
     * @param array<int, array<string, int|string>> $index
     * @return array<int, array<string, int|string>>
     */
    private function storeMissingRows(array $missing, array $found, array $index, string $csvPath, string $rowKey): array
    {
        $prune = true;
        foreach ($missing as $id) {
            $row = $found[$id] ?? [];
            if ($row !== []) {
                $index[$id] = $row;
            }
            $cachePath = $this->diskCache->path($csvPath, $rowKey . $id);
            if ($cachePath !== null) {
                $this->diskCache->write($cachePath, $row === [] ? [] : [$id => $row], $prune);
                $prune = false;
            }
        }

        return $index;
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
        if (isset($this->headers[$file])) {
            return $this->headers[$file];
        }
        $handle = $this->open($file);
        $header = fgetcsv($handle, separator: ',', enclosure: '"', escape: '');
        fclose($handle);

        return $this->headers[$file] = $header === false ? [] : array_map(
            static fn (?string $name): string => self::camelCase($name ?? ''),
            $header,
        );
    }

}
