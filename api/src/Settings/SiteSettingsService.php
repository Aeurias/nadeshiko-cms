<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Settings;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Reads and writes site settings, encrypting secrets.
 *
 * Plain settings are stored as-is and read back as-is.
 * Secret settings are encrypted with SettingsEncryption
 * before storage, so the raw stored value never holds the
 * plain secret. getSecret() decrypts values that carry the
 * 'enc:v1:' prefix.
 *
 * A secret row without the 'enc:v1:' prefix fails closed:
 * getSecret() throws SettingsDecryptionException instead of
 * returning the stored value, so a plaintext row planted
 * with database write access is never used as a credential.
 *
 * Key rotation caveat: the encryption key is derived from
 * the configured APP_KEY (supplied by the key provider in
 * the index wiring). Rotating APP_KEY makes every stored
 * secret unreadable — decryption fails, and each secret
 * must be re-entered after the rotation. Plain settings
 * are unaffected.
 *
 * Every key must match /^[a-z][a-z0-9_.-]{1,63}$/, the same
 * rule SiteSettingRecord validates; an invalid key throws
 * InvalidArgumentException('Invalid setting key.') before
 * the repository is touched.
 */
final class SiteSettingsService
{
    /**
     * Per-request load-all cache, keyed by setting key. Built
     * once from listAll() on first read; writes through this
     * service keep it coherent. One service instance serves
     * one PHP request in the wiring, so freshness matches the
     * previous per-key reads at one query per request.
     *
     * @var null|array<string, SiteSettingRecord>
     */
    private ?array $cache = null;

    public function __construct(
        private readonly SiteSettingsRepositoryInterface $repository,
        private readonly SettingsEncryption $encryption,
    ) {
    }

    /**
     * @return array<string, SiteSettingRecord>
     */
    private function loadAll(): array
    {
        if ($this->cache === null) {
            // Assign only after a successful load: a repository failure must
            // leave the cache unset so the next read retries instead of
            // serving empty defaults for the rest of the request.
            $loaded = [];
            foreach ($this->repository->listAll() as $record) {
                $loaded[$record->key] = $record;
            }
            $this->cache = $loaded;
        }

        return $this->cache;
    }

    private function cached(string $key): ?SiteSettingRecord
    {
        $all = $this->loadAll();

        return $all[$key] ?? null;
    }

    /**
     * The stored plain value for one key, exactly as saved,
     * or $default when no row matches. For plain settings
     * only: a secret row returns its ciphertext here, so use
     * getSecret() for secrets.
     */
    public function getPlain(string $key, ?string $default = null): ?string
    {
        self::validateKey($key);

        $record = $this->cached($key);
        if ($record === null) {
            return $default;
        }

        return $record->valueText;
    }

    /**
     * The effective guild-roster visibility: its own setting, or the
     * armory's when unset. Returns 'public', 'signed_in' or 'allowlist'.
     */
    public function armoryGuildVisibility(): string
    {
        return $this->getPlain('armory.guild_visibility', $this->getPlain('armory.visibility', 'signed_in')) ?? 'signed_in';
    }

    /**
     * The usable value for one secret key, or $default when
     * no row matches. Encrypted values ('enc:v1:' prefix) are
     * decrypted; a stored value without the prefix throws
     * SettingsDecryptionException (fail closed).
     */
    public function getSecret(string $key, ?string $default = null): ?string
    {
        self::validateKey($key);

        $record = $this->cached($key);
        if ($record === null) {
            return $default;
        }

        if ($this->encryption->isEncrypted($record->valueText)) {
            return $this->encryption->decrypt($record->valueText, $key);
        }

        throw new SettingsDecryptionException('Stored setting could not be decrypted.');
    }

    public function setPlain(string $key, string $value): void
    {
        self::validateKey($key);

        $now = self::nowUtc();
        $this->repository->put($key, $value, false, $now);
        if ($this->cache !== null) {
            $this->cache[$key] = new SiteSettingRecord($key, false, $value, $now);
        }
    }

    /**
     * Encrypt $value, then store the ciphertext as a secret.
     */
    public function setSecret(string $key, string $value): void
    {
        self::validateKey($key);

        $now = self::nowUtc();
        $stored = $this->encryption->encrypt($value, $key);
        $this->repository->put($key, $stored, true, $now);
        if ($this->cache !== null) {
            $this->cache[$key] = new SiteSettingRecord($key, true, $stored, $now);
        }
    }

    /**
     * Store many settings, encrypting the secret entries, in one
     * repository write when the repository supports bulk saving.
     *
     * Every key is validated before anything is encrypted or
     * written, so one invalid key changes nothing. The cache is
     * updated only after the repository write succeeds, so a
     * failed bulk save leaves every previously cached value as it
     * was.
     *
     * @param array<string, array{value: string, isSecret: bool}> $entries keyed by setting key
     */
    public function setMany(array $entries): void
    {
        foreach (array_keys($entries) as $key) {
            self::validateKey($key);
        }

        if ($entries === []) {
            return;
        }

        $now = self::nowUtc();
        $records = [];
        foreach ($entries as $key => $entry) {
            $records[] = new SiteSettingRecord(
                $key,
                $entry['isSecret'],
                $entry['isSecret'] ? $this->encryption->encrypt($entry['value'], $key) : $entry['value'],
                $now,
            );
        }

        $repository = $this->repository;
        if ($repository instanceof SiteSettingsBulkRepositoryInterface) {
            $repository->saveAll($records);
        } else {
            foreach ($records as $record) {
                $repository->put($record->key, $record->valueText, $record->isSecret, $record->updatedAt);
            }
        }

        if ($this->cache !== null) {
            foreach ($records as $record) {
                $this->cache[$record->key] = $record;
            }
        }
    }

    public function delete(string $key): void
    {
        self::validateKey($key);

        $this->repository->delete($key);
        if ($this->cache !== null) {
            unset($this->cache[$key]);
        }
    }

    public function has(string $key): bool
    {
        self::validateKey($key);

        return $this->cached($key) !== null;
    }

    /**
     * Every stored setting key, in ascending order.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        $keys = array_keys($this->loadAll());
        sort($keys);

        return $keys;
    }

    /**
     * Parse one plain setting as a boolean. '1' and 'true'
     * are true, '0' and 'false' are false; any other stored
     * value, or an absent key, gives $default.
     */
    public function getBool(string $key, bool $default): bool
    {
        $value = $this->getPlain($key);
        if ($value === '1' || $value === 'true') {
            return true;
        }

        if ($value === '0' || $value === 'false') {
            return false;
        }

        return $default;
    }

    /**
     * Parse one plain setting as an integer with
     * FILTER_VALIDATE_INT. Any other stored value, or an
     * absent key, gives $default.
     */
    public function getInt(string $key, ?int $default): ?int
    {
        $value = $this->getPlain($key);
        if ($value === null) {
            return $default;
        }

        $int = filter_var($value, FILTER_VALIDATE_INT);

        return $int === false ? $default : $int;
    }

    private static function validateKey(string $key): void
    {
        if (preg_match('/\A[a-z][a-z0-9_.-]{1,63}\z/', $key) !== 1) {
            throw new InvalidArgumentException('Invalid setting key.');
        }
    }

    private static function nowUtc(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
