<?php

declare(strict_types=1);

namespace Tabula\Exports;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tabula\Contracts\ExportStatusStore;
use Tabula\Support\ContainerConfig;
use Tabula\Support\IndexedCacheStore;
use Throwable;

/**
 * Resolves cache or database ExportStatusStore and manages export status lifecycle and pruning.
 */
final class ExportStatusManager
{
    public function store(?string $driver = null): ExportStatusStore
    {
        $driverName = $driver ?? ContainerConfig::string('tabula.exports.queue.status_store', 'cache');

        return match ($driverName) {
            'cache' => $this->makeCacheStore(ContainerConfig::nullableString('tabula.exports.queue.cache_store')),
            'database' => new DatabaseExportStatusStore(
                connection: ContainerConfig::nullableString('tabula.exports.queue.database_connection'),
                table: ContainerConfig::string('tabula.exports.queue.table', 'tabula_exports'),
            ),
            default => throw new InvalidArgumentException("Unsupported export status store [{$driverName}]."),
        };
    }

    /**
     * @param  array<string, mixed>  $record
     */
    public function put(string $exportId, array $record, ?int $ttlMinutes = null): void
    {
        $ttl = $ttlMinutes ?? $this->ttlMinutes();
        $this->store()->put($exportId, $record, $ttl);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(string $exportId): ?array
    {
        return $this->store()->get($exportId);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(string $exportId, array $attributes): void
    {
        $this->store()->update($exportId, $attributes);
    }

    public function delete(string $exportId): void
    {
        $this->store()->delete($exportId);
    }

    public function pruneExpired(): int
    {
        $pruned = $this->store('cache')->pruneExpired();

        try {
            $pruned += $this->store('database')->pruneExpired();
        } catch (Throwable) {
            // Optional database export table may not exist.
        }

        return $pruned;
    }

    public function ttlMinutes(): int
    {
        return ContainerConfig::int('tabula.exports.queue.ttl_minutes', 60, min: 1);
    }

    private function makeCacheStore(?string $cacheStore): ExportStatusStore
    {
        $store = new IndexedCacheStore(
            indexKey: 'tabula:exports:index',
            entryPrefix: 'tabula:export:',
            cacheStore: $cacheStore,
            indexMetaResolver: static fn (array $record, CarbonImmutable $expiresAt): array => [
                'expires_at' => $expiresAt->toIso8601String(),
                'disk' => $record['disk'] ?? null,
                'path' => $record['path'] ?? null,
            ],
            onEvict: static function (string $id, array $meta, ?array $record): void {
                $source = $record ?? $meta;
                $disk = $source['disk'] ?? null;
                $path = $source['path'] ?? null;

                if (is_string($disk) && $disk !== '' && is_string($path) && $path !== '') {
                    try {
                        Storage::disk($disk)->delete($path);
                    } catch (Throwable) {
                        // Ignore missing disk/file during cleanup.
                    }
                }
            },
        );

        return new class($store) implements ExportStatusStore
        {
            public function __construct(
                private readonly IndexedCacheStore $store,
            ) {}

            public function put(string $exportId, array $record, int $ttlMinutes): void
            {
                $ttl = max(1, $ttlMinutes);
                $expiresAt = isset($record['expires_at']) && is_string($record['expires_at'])
                    ? CarbonImmutable::parse($record['expires_at'])
                    : CarbonImmutable::now()->addMinutes($ttl);

                $this->store->put($exportId, $record, $expiresAt);
            }

            public function get(string $exportId): ?array
            {
                return $this->store->get($exportId, evictExpired: false);
            }

            public function update(string $exportId, array $attributes): void
            {
                $this->store->update(
                    $exportId,
                    static fn (?array $existing): array => $existing !== null
                        ? array_merge($existing, $attributes)
                        : $attributes,
                    CarbonImmutable::now()->addMinutes(60),
                );
            }

            public function delete(string $exportId): void
            {
                $this->store->delete($exportId);
            }

            public function pruneExpired(): int
            {
                return $this->store->pruneExpired();
            }
        };
    }
}
