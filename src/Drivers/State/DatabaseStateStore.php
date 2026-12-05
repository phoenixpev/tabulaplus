<?php

declare(strict_types=1);

namespace Tabula\Drivers\State;

use Illuminate\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tabula\Contracts\StateStore;
use Tabula\Drivers\Preferences\PreferenceManager;

/**
 * Database-backed query state persistence driver scoped by owner and optional tenant_scope, auto-disabled for guests.
 */
final class DatabaseStateStore implements StateStore
{
    public function __construct(
        private readonly ?string $connection = null,
        private readonly string $table = 'tabula_user_states',
        private readonly ?PreferenceManager $preferences = null,
    ) {}

    public function get(Request $request, string $tableName): ?array
    {
        $owner = $this->resolveOwner($request);

        if ($owner === null) {
            return null;
        }

        [$ownerType, $ownerId] = $owner;
        $tenantScope = $this->resolveTenantScope($request);

        $query = $this->db()->table($this->table)
            ->where('table_name', $tableName)
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId);
        $this->applyTenantScope($query, $tenantScope);

        $row = $query->first();

        if ($row === null) {
            return null;
        }

        $raw = $row->state ?? null;

        if (is_array($raw)) {
            $decoded = $raw;
        } elseif (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
        } else {
            return null;
        }

        if (! is_array($decoded) || $decoded === []) {
            return null;
        }

        unset($decoded['now']);

        return $decoded;
    }

    public function put(Request $request, string $tableName, array $state): void
    {
        $owner = $this->resolveOwner($request);

        if ($owner === null) {
            return;
        }

        [$ownerType, $ownerId] = $owner;
        $tenantScope = $this->resolveTenantScope($request);
        $sanitized = $state;
        unset($sanitized['now']);

        $encoded = json_encode($sanitized, JSON_THROW_ON_ERROR);
        $now = now();

        $persist = function () use ($tableName, $ownerType, $ownerId, $tenantScope, $encoded, $now): void {
            $this->db()->transaction(function () use ($tableName, $ownerType, $ownerId, $tenantScope, $encoded, $now): void {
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
                            'state' => $encoded,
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
                    'state' => $encoded,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            });
        };

        if ($tenantScope === null && Container::getInstance()->bound('cache')) {
            Cache::lock("tabula:upsert:{$tableName}:{$ownerType}:{$ownerId}", 5)->block(3, $persist);

            return;
        }

        $persist();
    }

    public function forget(Request $request, string $tableName): void
    {
        $owner = $this->resolveOwner($request);

        if ($owner === null) {
            return;
        }

        [$ownerType, $ownerId] = $owner;
        $tenantScope = $this->resolveTenantScope($request);

        $query = $this->db()->table($this->table)
            ->where('table_name', $tableName)
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId);
        $this->applyTenantScope($query, $tenantScope);

        $query->delete();
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function resolveOwner(Request $request): ?array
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

    private function resolveTenantScope(Request $request): ?string
    {
        return ($this->preferences ?? new PreferenceManager)->resolveTenantScope($request);
    }

    private function applyTenantScope(Builder $query, ?string $tenantScope): void
    {
        if ($tenantScope === null) {
            $query->whereNull('tenant_scope');
        } else {
            $query->where('tenant_scope', $tenantScope);
        }
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }
}
