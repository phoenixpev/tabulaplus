<?php

declare(strict_types=1);

namespace Tabula\Exports;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Storage;
use Tabula\Contracts\ExportStatusStore;

/**
 * Cache-backed ExportStatusStore tracking an index for deterministic expired artifact and record pruning.
 */
final class CacheExportStatusStore implements ExportStatusStore
{
    private const string INDEX_KEY = 'tabula:exports:index';

    public function __construct(
        private readonly ?string $cacheStore = null,
    ) {}

    public function put(string $exportId, array $record, int $ttlMinutes): void
    {
        $cache = $this->cache();
        $ttl = max(1, $ttlMinutes);
        $expiresAt = isset($record['expires_at']) && is_string($record['expires_at'])
            ? CarbonImmutable::parse($record['expires_at'])
            : CarbonImmutable::now()->addMinutes($ttl);

        $record['expires_at'] = $expiresAt->toIso8601String();
        $ttlSeconds = max(1, (int) CarbonImmutable::now()->diffInSeconds($expiresAt, false));
        $cache->put($this->entryKey($exportId), $record, $ttlSeconds);

        $this->updateIndex($exportId, $record);
    }

    public function get(string $exportId): ?array
    {
        $record = $this->cache()->get($this->entryKey($exportId));

        if (! is_array($record)) {
            return null;
        }

        if (isset($record['expires_at']) && is_string($record['expires_at'])) {
            if (CarbonImmutable::parse($record['expires_at'])->isPast()) {
                return null;
            }
        }

        return $record;
    }

    public function update(string $exportId, array $attributes): void
    {
        $cache = $this->cache();
        $existing = $cache->get($this->entryKey($exportId));
        $merged = is_array($existing) ? array_merge($existing, $attributes) : $attributes;

        $expiresAt = isset($merged['expires_at']) && is_string($merged['expires_at'])
            ? CarbonImmutable::parse($merged['expires_at'])
            : CarbonImmutable::now()->addMinutes(60);

        $merged['expires_at'] = $expiresAt->toIso8601String();
        $ttlSeconds = max(1, (int) CarbonImmutable::now()->diffInSeconds($expiresAt, false));

        $cache->put($this->entryKey($exportId), $merged, $ttlSeconds);
        $this->updateIndex($exportId, $merged);
    }

    public function delete(string $exportId): void
    {
        $cache = $this->cache();
        $existing = $cache->get($this->entryKey($exportId));

        if (is_array($existing)) {
            $this->deleteArtifactFile($existing);
        }

        $cache->forget($this->entryKey($exportId));

        $index = $cache->get(self::INDEX_KEY);

        if (is_array($index) && array_key_exists($exportId, $index)) {
            unset($index[$exportId]);
            $cache->forever(self::INDEX_KEY, $index);
        }
    }

    public function pruneExpired(): int
    {
        $cache = $this->cache();
        $index = $cache->get(self::INDEX_KEY);

        if (! is_array($index) || $index === []) {
            return 0;
        }

        $now = CarbonImmutable::now();
        $pruned = 0;
        $remaining = [];

        foreach ($index as $exportId => $meta) {
            $idStr = (string) $exportId;
            $metaArr = is_array($meta) ? $meta : [];
            $expiresAt = isset($metaArr['expires_at']) && is_string($metaArr['expires_at'])
                ? CarbonImmutable::parse($metaArr['expires_at'])
                : null;

            if ($expiresAt === null || $expiresAt->lte($now)) {
                $existing = $cache->get($this->entryKey($idStr));
                $this->deleteArtifactFile(is_array($existing) ? $existing : $metaArr);
                $cache->forget($this->entryKey($idStr));
                $pruned++;
            } else {
                $remaining[$idStr] = $metaArr;
            }
        }

        $cache->forever(self::INDEX_KEY, $remaining);

        return $pruned;
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function updateIndex(string $exportId, array $record): void
    {
        $cache = $this->cache();
        $index = $cache->get(self::INDEX_KEY);
        $entries = is_array($index) ? $index : [];

        $entries[$exportId] = [
            'expires_at' => $record['expires_at'] ?? CarbonImmutable::now()->addMinutes(60)->toIso8601String(),
            'disk' => $record['disk'] ?? null,
            'path' => $record['path'] ?? null,
        ];

        $cache->forever(self::INDEX_KEY, $entries);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function deleteArtifactFile(array $meta): void
    {
        $disk = $meta['disk'] ?? null;
        $path = $meta['path'] ?? null;

        if (is_string($disk) && $disk !== '' && is_string($path) && $path !== '') {
            try {
                Storage::disk($disk)->delete($path);
            } catch (\Throwable) {
                // Ignore missing disk/file during cleanup.
            }
        }
    }

    private function entryKey(string $exportId): string
    {
        return "tabula:export:{$exportId}";
    }

    private function cache(): CacheRepository
    {
        /** @var CacheFactory $factory */
        $factory = Container::getInstance()->make('cache');

        return $factory->store($this->cacheStore !== '' ? $this->cacheStore : null);
    }
}
