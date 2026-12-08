<?php

declare(strict_types=1);

namespace Tabula\Support;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Throwable;

/**
 * Shared cache store managing TTL-bounded records alongside a central index for deterministic pruning.
 *
 * @internal
 */
final class IndexedCacheStore
{
    /**
     * @param  (Closure(array<string, mixed>, CarbonImmutable): array<string, mixed>)|null  $indexMetaResolver
     * @param  (Closure(string, array<string, mixed>, array<string, mixed>|null): void)|null  $onEvict
     */
    public function __construct(
        private readonly string $indexKey,
        private readonly string $entryPrefix,
        private readonly ?string $cacheStore = null,
        private readonly ?Closure $indexMetaResolver = null,
        private readonly ?Closure $onEvict = null,
    ) {}

    /**
     * Store a record with explicit expiration and record it in the index.
     *
     * @param  array<string, mixed>  $payload
     */
    public function put(string $id, array $payload, CarbonImmutable $expiresAt): void
    {
        $payload['expires_at'] = $expiresAt->toIso8601String();
        $ttlSeconds = max(1, (int) CarbonImmutable::now()->diffInSeconds($expiresAt, false));

        $cache = $this->cache();
        $cache->put($this->entryKey($id), $payload, $ttlSeconds);
        $this->writeIndexEntry($cache, $id, $payload, $expiresAt);
    }

    /**
     * Read and atomically update an existing (or new) record via mutator callback.
     *
     * @param  Closure(array<string, mixed>|null): (array<string, mixed>|null)  $mutator
     * @return array<string, mixed>|null
     */
    public function update(string $id, Closure $mutator, ?CarbonImmutable $defaultExpiresAt = null): ?array
    {
        $cache = $this->cache();
        $existing = $cache->get($this->entryKey($id));
        $updated = $mutator(is_array($existing) ? $existing : null);

        if (! is_array($updated)) {
            return null;
        }

        $expiresAt = $this->parseExpiresAt($updated['expires_at'] ?? null)
            ?? $defaultExpiresAt
            ?? CarbonImmutable::now()->addMinutes(60);

        $this->put($id, $updated, $expiresAt);
        $updated['expires_at'] = $expiresAt->toIso8601String();

        return $updated;
    }

    /**
     * Fetch a record if present and unexpired; optionally evicts expired records.
     *
     * @return array<string, mixed>|null
     */
    public function get(string $id, bool $evictExpired = true): ?array
    {
        $cache = $this->cache();
        $record = $cache->get($this->entryKey($id));

        if (! is_array($record)) {
            if ($evictExpired) {
                $index = $cache->get($this->indexKey);

                if (is_array($index) && array_key_exists($id, $index)) {
                    $meta = $this->normalizeIndexEntry($index[$id]);
                    $expiresAt = $this->parseExpiresAt($meta['expires_at'] ?? null);

                    if ($expiresAt === null || $expiresAt->isPast()) {
                        $this->delete($id);
                    }
                }
            }

            return null;
        }

        $expiresAt = $this->parseExpiresAt($record['expires_at'] ?? null);

        if ($expiresAt === null || $expiresAt->isPast()) {
            if ($evictExpired) {
                $this->delete($id);
            }

            return null;
        }

        return $record;
    }

    /**
     * Delete a record, invoke any eviction hook, and remove it from the index.
     */
    public function delete(string $id): void
    {
        $cache = $this->cache();
        $existing = $cache->get($this->entryKey($id));
        $index = $cache->get($this->indexKey);
        $entries = is_array($index) ? $index : [];
        $meta = array_key_exists($id, $entries) ? $this->normalizeIndexEntry($entries[$id]) : [];

        if ($this->onEvict !== null && (is_array($existing) || $meta !== [])) {
            ($this->onEvict)($id, $meta, is_array($existing) ? $existing : null);
        }

        $cache->forget($this->entryKey($id));

        if (array_key_exists($id, $entries)) {
            unset($entries[$id]);
            $cache->forever($this->indexKey, $entries);
        }
    }

    /**
     * Prune expired (or custom predicate matched) records from both cache and index.
     *
     * @param  (Closure(string, array<string, mixed>, array<string, mixed>|null, CarbonImmutable): bool)|null  $shouldPrune
     */
    public function pruneExpired(?Closure $shouldPrune = null): int
    {
        $cache = $this->cache();
        $index = $cache->get($this->indexKey);

        if (! is_array($index) || $index === []) {
            return 0;
        }

        $now = CarbonImmutable::now();
        $pruned = 0;
        $remaining = [];

        foreach ($index as $id => $rawMeta) {
            $idStr = (string) $id;
            $meta = $this->normalizeIndexEntry($rawMeta);
            $expiresAt = $this->parseExpiresAt($meta['expires_at'] ?? null);
            $expiredByIndex = $expiresAt === null || $expiresAt->lte($now);

            $record = null;
            $needsRecord = $shouldPrune !== null || ($expiredByIndex && $this->onEvict !== null);

            if ($needsRecord) {
                $existing = $cache->get($this->entryKey($idStr));
                $record = is_array($existing) ? $existing : null;
            }

            $evict = $shouldPrune !== null
                ? (bool) $shouldPrune($idStr, $meta, $record, $now)
                : $expiredByIndex;

            if ($evict) {
                if ($this->onEvict !== null) {
                    ($this->onEvict)($idStr, $meta, $record);
                }

                $cache->forget($this->entryKey($idStr));
                $pruned++;
            } else {
                $remaining[$idStr] = is_array($record)
                    ? $this->buildIndexEntry($record, $expiresAt ?? $now)
                    : (is_array($rawMeta) ? $rawMeta : $meta);
            }
        }

        $cache->forever($this->indexKey, $remaining);

        return $pruned;
    }

    private function entryKey(string $id): string
    {
        return $this->entryPrefix.$id;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function writeIndexEntry(CacheRepository $cache, string $id, array $payload, CarbonImmutable $expiresAt): void
    {
        $index = $cache->get($this->indexKey);
        $entries = is_array($index) ? $index : [];
        $entries[$id] = $this->buildIndexEntry($payload, $expiresAt);
        $cache->forever($this->indexKey, $entries);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function buildIndexEntry(array $payload, CarbonImmutable $expiresAt): array
    {
        if ($this->indexMetaResolver !== null) {
            return ($this->indexMetaResolver)($payload, $expiresAt);
        }

        return [
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeIndexEntry(mixed $entry): array
    {
        if (is_array($entry)) {
            return $entry;
        }

        if (is_string($entry) && $entry !== '') {
            return ['expires_at' => $entry];
        }

        return [];
    }

    private function parseExpiresAt(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    private function cache(): CacheRepository
    {
        return ContainerConfig::cacheStore($this->cacheStore);
    }
}
