<?php

declare(strict_types=1);

namespace Tabula\Snapshots;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Database-backed ShareableSnapshotStore using tabula_shareable_snapshots.
 */
final class DatabaseSnapshotStore implements ShareableSnapshotStore
{
    public function __construct(
        private readonly ?string $connection = null,
        private readonly string $table = 'tabula_shareable_snapshots',
    ) {}

    public function put(
        string $id,
        string $tableName,
        ?string $ownerType,
        ?string $ownerId,
        ?string $tenantScope,
        array $state,
        CarbonImmutable $expiresAt,
    ): void {
        $now = now();

        $this->db()->table($this->table)->insert([
            'id' => $id,
            'table_name' => $tableName,
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'tenant_scope' => $tenantScope,
            'state' => json_encode($state, JSON_THROW_ON_ERROR),
            'expires_at' => $expiresAt->toDateTimeString(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function get(string $id, string $tableName): ?array
    {
        $row = $this->db()->table($this->table)
            ->where('id', $id)
            ->where('table_name', $tableName)
            ->first();

        if ($row === null) {
            return null;
        }

        $expiresAt = CarbonImmutable::parse((string) $row->expires_at);

        if ($expiresAt->isPast()) {
            return null;
        }

        $rawState = $row->state ?? null;
        $decoded = is_array($rawState)
            ? $rawState
            : (is_string($rawState) && $rawState !== '' ? json_decode($rawState, true) : []);

        return [
            'id' => (string) $row->id,
            'table_name' => (string) $row->table_name,
            'tenant_scope' => is_string($row->tenant_scope ?? null) ? $row->tenant_scope : null,
            'state' => is_array($decoded) ? $decoded : [],
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }

    public function delete(string $id): void
    {
        $this->db()->table($this->table)->where('id', $id)->delete();
    }

    public function pruneExpired(): int
    {
        if (! Schema::connection($this->connection)->hasTable($this->table)) {
            return 0;
        }

        return $this->db()->table($this->table)
            ->where('expires_at', '<=', CarbonImmutable::now()->toDateTimeString())
            ->delete();
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }
}
