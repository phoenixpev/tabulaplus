<?php

declare(strict_types=1);

namespace Tabula\Exports;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use InvalidArgumentException;
use Tabula\Contracts\ExportStatusStore;

/**
 * Resolves cache or database ExportStatusStore and manages export status lifecycle and pruning.
 */
final class ExportStatusManager
{
    public function store(?string $driver = null): ExportStatusStore
    {
        $config = $this->resolveConfig();
        $driverName = $driver ?? ($config?->get('tabula.exports.queue.status_store', 'cache') ?? 'cache');

        return match ($driverName) {
            'cache' => new CacheExportStatusStore(
                cacheStore: is_string($config?->get('tabula.exports.queue.cache_store'))
                    ? $config->get('tabula.exports.queue.cache_store')
                    : null,
            ),
            'database' => new DatabaseExportStatusStore(
                connection: is_string($config?->get('tabula.exports.queue.database_connection'))
                    ? $config->get('tabula.exports.queue.database_connection')
                    : null,
                table: is_string($config?->get('tabula.exports.queue.table')) && $config->get('tabula.exports.queue.table') !== ''
                    ? $config->get('tabula.exports.queue.table')
                    : 'tabula_exports',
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
        } catch (\Throwable) {
            // Optional database export table may not exist.
        }

        return $pruned;
    }

    public function ttlMinutes(): int
    {
        $val = $this->resolveConfig()?->get('tabula.exports.queue.ttl_minutes', 60);

        return is_numeric($val) ? max(1, (int) $val) : 60;
    }

    private function resolveConfig(): ?ConfigRepository
    {
        $container = Container::getInstance();

        if (! $container->bound('config')) {
            return null;
        }

        $repo = $container->make('config');

        return $repo instanceof ConfigRepository ? $repo : null;
    }
}
