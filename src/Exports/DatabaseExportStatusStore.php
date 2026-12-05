<?php

declare(strict_types=1);

namespace Tabula\Exports;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tabula\Contracts\ExportStatusStore;

/**
 * Database-backed ExportStatusStore for queued export tracking and cleanup.
 */
final class DatabaseExportStatusStore implements ExportStatusStore
{
    public function __construct(
        private readonly ?string $connection = null,
        private readonly string $table = 'tabula_exports',
    ) {}

    public function put(string $exportId, array $record, int $ttlMinutes): void
    {
        $expiresAt = isset($record['expires_at']) && is_string($record['expires_at'])
            ? CarbonImmutable::parse($record['expires_at'])
            : CarbonImmutable::now()->addMinutes(max(1, $ttlMinutes));

        $now = now();

        $this->db()->table($this->table)->insert([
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
        ]);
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

        return [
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
        ];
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

        $payload = ['updated_at' => now()];

        foreach ($allowed as $key) {
            if (array_key_exists($key, $attributes)) {
                $payload[$key] = $key === 'expires_at' && is_string($attributes[$key])
                    ? CarbonImmutable::parse($attributes[$key])->toDateTimeString()
                    : $attributes[$key];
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
            } catch (\Throwable) {
                // Ignore missing storage file.
            }
        }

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
                } catch (\Throwable) {
                    // Ignore missing storage file.
                }
            }

            $count++;
        }

        $this->db()->table($this->table)->where('expires_at', '<=', $cutoff)->delete();

        return $count;
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }
}
