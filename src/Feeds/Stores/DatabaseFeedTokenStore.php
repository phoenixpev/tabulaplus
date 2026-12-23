<?php

declare(strict_types=1);

namespace Tabula\Feeds\Stores;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Contracts\FeedTokenStore;
use Tabula\Feeds\DTO\FeedTokenRecord;

/**
 * Database-backed FeedTokenStore targeting the optional tabula_data_feeds migration table.
 */
final class DatabaseFeedTokenStore implements FeedTokenStore
{
    public function __construct(
        private readonly ?string $connection = null,
        private readonly string $table = 'tabula_data_feeds',
    ) {}

    public function isServerBacked(): bool
    {
        return true;
    }

    public function create(FeedTokenRecord $record): FeedTokenRecord
    {
        $id = $record->id !== '' ? $record->id : (string) Str::ulid();
        $now = CarbonImmutable::now('UTC');
        $createdAt = ($record->createdAt ?? $now)->utc();
        $updatedAt = ($record->updatedAt ?? $now)->utc();

        $this->db()->table($this->table)->insert([
            'id' => $id,
            'table_name' => $record->tableName,
            'table_class' => $record->tableClass,
            'route_name_prefix' => $record->routeNamePrefix,
            'route_params' => json_encode($record->routeParams, JSON_THROW_ON_ERROR),
            'tenant_scope' => $record->tenantScope,
            'owner_id' => $record->ownerId,
            'name' => $record->name,
            'format' => $record->format,
            'token_hash' => $record->tokenHash,
            'token_prefix' => $record->tokenPrefix,
            'query_state' => json_encode($record->queryState, JSON_THROW_ON_ERROR),
            'columns' => $record->columns !== null ? json_encode($record->columns, JSON_THROW_ON_ERROR) : null,
            'max_rows' => $record->maxRows,
            'expires_at' => $record->expiresAt->utc()->toDateTimeString(),
            'revoked_at' => $record->revokedAt?->utc()->toDateTimeString(),
            'last_accessed_at' => $record->lastAccessedAt?->utc()->toDateTimeString(),
            'access_count' => $record->accessCount,
            'created_at' => $createdAt->toDateTimeString(),
            'updated_at' => $updatedAt->toDateTimeString(),
        ]);

        return $this->findById($id) ?? $record;
    }

    public function findById(string $id): ?FeedTokenRecord
    {
        $row = $this->db()->table($this->table)->where('id', $id)->first();

        return $row !== null ? $this->hydrate($row) : null;
    }

    public function findByTokenHash(string $tokenHash): ?FeedTokenRecord
    {
        $row = $this->db()->table($this->table)->where('token_hash', $tokenHash)->first();

        return $row !== null ? $this->hydrate($row) : null;
    }

    public function listForOwner(string $tableName, string $ownerId, ?string $tenantScope): array
    {
        $query = $this->db()->table($this->table)
            ->where('table_name', $tableName)
            ->where('owner_id', $ownerId);
        $this->applyTenantScope($query, $tenantScope);

        $rows = $query->orderByDesc('created_at')->orderByDesc('id')->get();
        $records = [];

        foreach ($rows as $row) {
            $records[] = $this->hydrate($row);
        }

        return $records;
    }

    public function countActiveForOwner(string $tableName, string $ownerId, ?string $tenantScope): int
    {
        $nowSql = CarbonImmutable::now('UTC')->toDateTimeString();

        $query = $this->db()->table($this->table)
            ->where('table_name', $tableName)
            ->where('owner_id', $ownerId)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', $nowSql);
        $this->applyTenantScope($query, $tenantScope);

        return $query->count();
    }

    public function revoke(
        string $id,
        string $tableName,
        string $ownerId,
        ?string $tenantScope,
        CarbonImmutable $revokedAt,
    ): ?FeedTokenRecord {
        $query = $this->db()->table($this->table)
            ->where('id', $id)
            ->where('table_name', $tableName)
            ->where('owner_id', $ownerId);
        $this->applyTenantScope($query, $tenantScope);

        $existing = $query->first();
        if ($existing === null) {
            return null;
        }

        $record = $this->hydrate($existing);
        if ($record->isRevoked()) {
            return $record;
        }

        $revokedSql = $revokedAt->utc()->toDateTimeString();

        $updateQuery = $this->db()->table($this->table)
            ->where('id', $id)
            ->where('table_name', $tableName)
            ->where('owner_id', $ownerId);
        $this->applyTenantScope($updateQuery, $tenantScope);
        $updateQuery->update([
            'revoked_at' => $revokedSql,
            'updated_at' => $revokedSql,
        ]);

        return $this->findById($id);
    }

    public function recordAccess(string $id, CarbonImmutable $accessedAt): void
    {
        $timestamp = $accessedAt->utc()->toDateTimeString();

        $this->db()->table($this->table)
            ->where('id', $id)
            ->increment('access_count', 1, [
                'last_accessed_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);
    }

    public function pruneExpired(CarbonImmutable $cutoff): int
    {
        $cutoffSql = $cutoff->utc()->toDateTimeString();

        return $this->db()->table($this->table)
            ->where(static function (Builder $query) use ($cutoffSql): void {
                $query->where(static function (Builder $revoked) use ($cutoffSql): void {
                    $revoked->whereNotNull('revoked_at')->where('revoked_at', '<=', $cutoffSql);
                })->orWhere('expires_at', '<=', $cutoffSql);
            })
            ->delete();
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }

    private function applyTenantScope(Builder $query, ?string $tenantScope): void
    {
        if ($tenantScope === null) {
            $query->whereNull('tenant_scope');
        } else {
            $query->where('tenant_scope', $tenantScope);
        }
    }

    private function hydrate(object $row): FeedTokenRecord
    {
        $routeParams = $this->decodeJsonArray($row->route_params ?? null);
        $queryState = $this->decodeJsonArray($row->query_state ?? null);

        $columns = null;
        if (isset($row->columns) && is_string($row->columns) && $row->columns !== '') {
            $decoded = json_decode($row->columns, true);
            if (is_array($decoded)) {
                $columns = array_values(array_map(static fn (mixed $col): string => (string) $col, $decoded));
            }
        }

        /** @var class-string<AbstractTable> $tableClass */
        $tableClass = (string) $row->table_class;

        return new FeedTokenRecord(
            id: (string) $row->id,
            tableName: (string) $row->table_name,
            tableClass: $tableClass,
            routeNamePrefix: (string) $row->route_name_prefix,
            routeParams: $routeParams,
            tenantScope: isset($row->tenant_scope) && is_string($row->tenant_scope) && $row->tenant_scope !== ''
                ? $row->tenant_scope
                : null,
            ownerId: (string) $row->owner_id,
            name: (string) $row->name,
            format: (string) $row->format,
            tokenHash: (string) $row->token_hash,
            tokenPrefix: (string) $row->token_prefix,
            queryState: $queryState,
            columns: $columns,
            maxRows: max(1, (int) $row->max_rows),
            expiresAt: CarbonImmutable::parse((string) $row->expires_at, 'UTC')->utc(),
            revokedAt: $this->parseNullableTimestamp($row->revoked_at ?? null),
            lastAccessedAt: $this->parseNullableTimestamp($row->last_accessed_at ?? null),
            accessCount: max(0, (int) $row->access_count),
            createdAt: $this->parseNullableTimestamp($row->created_at ?? null),
            updatedAt: $this->parseNullableTimestamp($row->updated_at ?? null),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonArray(mixed $value): array
    {
        if (! is_string($value) || $value === '') {
            return [];
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function parseNullableTimestamp(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return CarbonImmutable::parse($value, 'UTC')->utc();
    }
}
