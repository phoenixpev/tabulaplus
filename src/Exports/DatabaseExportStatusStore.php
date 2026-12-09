<?php

declare(strict_types=1);

namespace Tabula\Exports;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tabula\Contracts\ExportStatusStore;
use Tabula\Support\ContainerConfig;
use Throwable;

/**
 * Database-backed ExportStatusStore for queued export tracking and cleanup.
 */
final class DatabaseExportStatusStore implements ExportStatusStore
{
    /** @var list<string> */
    private const array META_KEYS = [
        'table_class',
        'route_scope',
        'parent_scope',
        'tenant_scope',
        'fingerprint',
        'approval',
        'audit',
    ];

    public function __construct(
        private readonly ?string $connection = null,
        private readonly string $table = 'tabula_exports',
    ) {}

    public function put(string $exportId, array $record, int $ttlMinutes): void
    {
        $appTimezone = CarbonImmutable::now()->getTimezone();
        $rawExpiresAt = $record['expires_at'] ?? null;
        $expiresAt = (is_string($rawExpiresAt) && $rawExpiresAt !== '') || $rawExpiresAt instanceof DateTimeInterface
            ? CarbonImmutable::parse($rawExpiresAt)->setTimezone($appTimezone)
            : CarbonImmutable::now($appTimezone)->addMinutes(max(1, $ttlMinutes));

        $now = now();
        $meta = $this->extractMeta($record);

        $row = [
            'id' => $exportId,
            'table_name' => (string) ($record['table_name'] ?? ''),
            'owner_id' => (string) ($record['owner_id'] ?? ''),
            'status' => (string) ($record['status'] ?? 'pending'),
            'format' => (string) ($record['format'] ?? 'csv'),
            'disk' => $record['disk'] ?? null,
            'path' => $record['path'] ?? null,
            'filename' => $record['filename'] ?? null,
            'processed_rows' => (int) ($record['processed_rows'] ?? 0),
            'total_rows' => $record['total_rows'] ?? null,
            'download_url' => $record['download_url'] ?? null,
            'error' => $record['error'] ?? null,
            'expires_at' => $expiresAt->toDateTimeString(),
            'created_at' => $now,
            'updated_at' => $now,
        ];

        if ($meta !== []) {
            if ($this->hasMetaColumn()) {
                $row['meta'] = json_encode($meta, JSON_THROW_ON_ERROR);
            } else {
                $this->putSideMeta($exportId, $meta, $expiresAt);
            }
        }

        $this->db()->table($this->table)->insert($row);
    }

    public function get(string $exportId): ?array
    {
        $row = $this->db()->table($this->table)->where('id', $exportId)->first();

        if ($row === null) {
            return null;
        }

        if ($row->expires_at !== null && CarbonImmutable::parse((string) $row->expires_at)->isPast()) {
            return null;
        }

        $meta = $this->readRowMeta($row, $exportId);

        return array_merge($meta, [
            'export_id' => (string) $row->id,
            'table_name' => (string) $row->table_name,
            'owner_id' => (string) $row->owner_id,
            'status' => (string) $row->status,
            'format' => (string) $row->format,
            'disk' => $row->disk,
            'path' => $row->path,
            'filename' => $row->filename,
            'processed_rows' => (int) $row->processed_rows,
            'total_rows' => $row->total_rows !== null ? (int) $row->total_rows : null,
            'download_url' => $row->download_url,
            'error' => $row->error,
            'expires_at' => $row->expires_at !== null
                ? CarbonImmutable::parse((string) $row->expires_at)->toIso8601String()
                : null,
        ]);
    }

    public function update(string $exportId, array $attributes): void
    {
        $allowed = [
            'status',
            'disk',
            'path',
            'filename',
            'processed_rows',
            'total_rows',
            'download_url',
            'error',
            'expires_at',
        ];

        $appTimezone = CarbonImmutable::now()->getTimezone();
        $payload = ['updated_at' => now()];
        $updatedExpiresAt = null;

        foreach ($allowed as $key) {
            if (array_key_exists($key, $attributes)) {
                $value = $attributes[$key];

                if ($key === 'expires_at' && ((is_string($value) && $value !== '') || $value instanceof DateTimeInterface)) {
                    $updatedExpiresAt = CarbonImmutable::parse($value)->setTimezone($appTimezone);
                    $payload[$key] = $updatedExpiresAt->toDateTimeString();
                } else {
                    $payload[$key] = $value;
                }
            }
        }

        $newMeta = $this->extractMeta($attributes);

        if ($newMeta !== []) {
            $hasMetaColumn = $this->hasMetaColumn();
            $row = $this->db()->table($this->table)->where('id', $exportId)->first();

            if ($row !== null) {
                $existingMeta = $this->readRowMeta($row, $exportId);
                $mergedMeta = array_merge($existingMeta, $newMeta);

                if ($hasMetaColumn) {
                    $payload['meta'] = json_encode($mergedMeta, JSON_THROW_ON_ERROR);
                } else {
                    $expiresAt = $updatedExpiresAt
                        ?? ($row->expires_at !== null
                            ? CarbonImmutable::parse((string) $row->expires_at)
                            : CarbonImmutable::now($appTimezone)->addMinutes(60));
                    $this->putSideMeta($exportId, $mergedMeta, $expiresAt);
                }
            }
        }

        $this->db()->table($this->table)->where('id', $exportId)->update($payload);
    }

    public function delete(string $exportId): void
    {
        $row = $this->db()->table($this->table)->where('id', $exportId)->first();

        if ($row !== null && is_string($row->disk ?? null) && is_string($row->path ?? null)) {
            try {
                Storage::disk($row->disk)->delete($row->path);
            } catch (Throwable) {
                // Ignore missing storage file.
            }
        }

        $this->forgetSideMeta($exportId);
        $this->db()->table($this->table)->where('id', $exportId)->delete();
    }

    public function pruneExpired(): int
    {
        if (! Schema::connection($this->connection)->hasTable($this->table)) {
            return 0;
        }

        $cutoff = CarbonImmutable::now()->toDateTimeString();
        $expired = $this->db()->table($this->table)->where('expires_at', '<=', $cutoff)->get();
        $count = 0;

        foreach ($expired as $row) {
            if (is_string($row->disk ?? null) && $row->disk !== '' && is_string($row->path ?? null) && $row->path !== '') {
                try {
                    Storage::disk($row->disk)->delete($row->path);
                } catch (Throwable) {
                    // Ignore missing storage file.
                }
            }

            $this->forgetSideMeta((string) $row->id);
            $count++;
        }

        $this->db()->table($this->table)->where('expires_at', '<=', $cutoff)->delete();

        return $count;
    }

    /**
     * @param  array<string, mixed>  $source
     * @return array<string, mixed>
     */
    private function extractMeta(array $source): array
    {
        $meta = [];

        foreach (self::META_KEYS as $key) {
            if (array_key_exists($key, $source)) {
                $meta[$key] = $source[$key];
            }
        }

        return $meta;
    }

    /**
     * @return array<string, mixed>
     */
    private function readRowMeta(object $row, string $exportId): array
    {
        if (property_exists($row, 'meta') && is_string($row->meta) && $row->meta !== '') {
            $decoded = json_decode($row->meta, true);

            if (is_array($decoded)) {
                return $decoded;
            }
        }

        $cache = ContainerConfig::optionalCacheStore(configKey: 'tabula.exports.queue.cache_store');
        $cached = $cache?->get($this->metaCacheKey($exportId));

        return is_array($cached) ? $cached : [];
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function putSideMeta(string $exportId, array $meta, CarbonImmutable $expiresAt): void
    {
        $cache = ContainerConfig::optionalCacheStore(configKey: 'tabula.exports.queue.cache_store');

        if ($cache === null) {
            return;
        }

        $ttlSeconds = max(60, (int) CarbonImmutable::now()->diffInSeconds($expiresAt, false));
        $cache->put($this->metaCacheKey($exportId), $meta, $ttlSeconds);
    }

    private function forgetSideMeta(string $exportId): void
    {
        ContainerConfig::optionalCacheStore(configKey: 'tabula.exports.queue.cache_store')
            ?->forget($this->metaCacheKey($exportId));
    }

    private function metaCacheKey(string $exportId): string
    {
        return "tabula:export:meta:{$exportId}";
    }

    private function hasMetaColumn(): bool
    {
        try {
            return Schema::connection($this->connection)->hasColumn($this->table, 'meta');
        } catch (Throwable) {
            return false;
        }
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }
}
