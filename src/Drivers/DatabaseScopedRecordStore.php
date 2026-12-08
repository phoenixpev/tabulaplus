<?php

declare(strict_types=1);

namespace Tabula\Drivers;

use Illuminate\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Shared owner- and tenant-scoped database record CRUD with namespaced nullable-tenant upsert locks.
 *
 * @internal
 */
final class DatabaseScopedRecordStore
{
    public function __construct(
        private readonly string $table,
        private readonly string $lockNamespace,
        private readonly ?string $connection = null,
    ) {}

    public function db(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    public function resolveOwner(Request $request): ?array
    {
        $user = $request->user();

        if ($user === null) {
            return null;
        }

        $ownerType = $user instanceof Model ? $user->getMorphClass() : $user::class;
        $identifier = $user->getAuthIdentifier();

        if (! is_scalar($identifier) || (string) $identifier === '') {
            return null;
        }

        return [$ownerType, (string) $identifier];
    }

    public function applyTenantScope(Builder $query, ?string $tenantScope): void
    {
        if ($tenantScope === null) {
            $query->whereNull('tenant_scope');
        } else {
            $query->where('tenant_scope', $tenantScope);
        }
    }

    public function getRecord(Request $request, string $tableName, ?string $tenantScope): ?object
    {
        $owner = $this->resolveOwner($request);

        if ($owner === null) {
            return null;
        }

        [$ownerType, $ownerId] = $owner;

        $query = $this->db()->table($this->table)
            ->where('table_name', $tableName)
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId);
        $this->applyTenantScope($query, $tenantScope);

        return $query->first();
    }

    /**
     * @param  array<string, mixed>  $updateAttributes
     * @param  array<string, mixed>  $insertAttributes
     */
    public function upsertRecord(
        Request $request,
        string $tableName,
        ?string $tenantScope,
        array $updateAttributes,
        array $insertAttributes = [],
    ): void {
        $owner = $this->resolveOwner($request);

        if ($owner === null) {
            return;
        }

        [$ownerType, $ownerId] = $owner;
        $now = now();

        $persist = function () use ($tableName, $ownerType, $ownerId, $tenantScope, $updateAttributes, $insertAttributes, $now): void {
            $this->db()->transaction(function () use ($tableName, $ownerType, $ownerId, $tenantScope, $updateAttributes, $insertAttributes, $now): void {
                $query = $this->db()->table($this->table)
                    ->where('table_name', $tableName)
                    ->where('owner_type', $ownerType)
                    ->where('owner_id', $ownerId);
                $this->applyTenantScope($query, $tenantScope);

                $rows = $query->orderBy('created_at')->orderBy('id')->lockForUpdate()->get();

                if ($rows->isNotEmpty()) {
                    $duplicateIds = $rows->skip(1)->pluck('id')->all();

                    if ($duplicateIds !== []) {
                        $this->db()->table($this->table)
                            ->whereIn('id', $duplicateIds)
                            ->delete();
                    }

                    $this->db()->table($this->table)
                        ->where('id', $rows->first()->id)
                        ->update([
                            ...$updateAttributes,
                            'updated_at' => $now,
                        ]);

                    return;
                }

                $this->db()->table($this->table)->insert([
                    'id' => (string) Str::ulid(),
                    'table_name' => $tableName,
                    'owner_type' => $ownerType,
                    'owner_id' => $ownerId,
                    'tenant_scope' => $tenantScope,
                    ...($insertAttributes !== [] ? $insertAttributes : $updateAttributes),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            });
        };

        if ($tenantScope === null && Container::getInstance()->bound('cache')) {
            Cache::lock("tabula:upsert:{$this->lockNamespace}:{$tableName}:{$ownerType}:{$ownerId}", 5)->block(3, $persist);

            return;
        }

        $persist();
    }

    public function deleteRecord(Request $request, string $tableName, ?string $tenantScope): void
    {
        $owner = $this->resolveOwner($request);

        if ($owner === null) {
            return;
        }

        [$ownerType, $ownerId] = $owner;

        $query = $this->db()->table($this->table)
            ->where('table_name', $tableName)
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId);
        $this->applyTenantScope($query, $tenantScope);

        $query->delete();
    }
}
